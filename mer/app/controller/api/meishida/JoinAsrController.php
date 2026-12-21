<?php
// +----------------------------------------------------------------------
// | 每食达二开：P3 入驻语音转文字（硅基流动 OpenAI 兼容 ASR）
// | 路由：POST /api/meishida/join/asr
// | 说明：必须携带 join_token；音频不落盘、不入库，仅转发转写；
// |       同 uid 每小时 60 次、每日 200 次；单文件 ≤10MB、≤60 秒。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use app\common\services\meishida\JoinTokenService;
use think\facade\Cache;

class JoinAsrController extends BaseController
{
    const HOUR_LIMIT = 60;
    const DAY_LIMIT = 200;
    const MAX_SIZE = 10485760; // 10MB

    public function transcribe()
    {
        $data = $this->request->post();
        $token = trim((string)($this->request->header('x-join-token', '') ?: ($data['join_token'] ?? '')));
        try {
            $auth = app()->make(JoinTokenService::class)->resolve($token);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $uid = (int)$auth['uid'];
        $hourKey = 'msd_join_asr_h_' . $uid . '_' . date('YmdH');
        $dayKey = 'msd_join_asr_d_' . $uid . '_' . date('Ymd');
        if ((int)Cache::get($hourKey, 0) >= self::HOUR_LIMIT) {
            return app('json')->fail('语音识别太频繁，请稍后再试');
        }
        if ((int)Cache::get($dayKey, 0) >= self::DAY_LIMIT) {
            return app('json')->fail('今日语音识别次数已达上限，请直接输入文字');
        }

        $file = $this->request->file('file');
        if (!$file) {
            return app('json')->fail('请录制语音后再试');
        }
        $file = is_array($file) ? $file[0] : $file;
        if (!($file instanceof \think\file\UploadedFile)) {
            return app('json')->fail('录音文件不正确，请重新录制');
        }
        if ((int)$file->getSize() <= 0) {
            return app('json')->fail('录音为空，请重新录制');
        }
        if ((int)$file->getSize() > self::MAX_SIZE) {
            return app('json')->fail('录音太大，请控制在 60 秒内');
        }
        if (!$file->isValid()) {
            return app('json')->fail('录音上传失败，请重新录制');
        }

        $ext = strtolower((string)$file->getOriginalExtension());
        $mime = (string)$file->getOriginalMime() ?: 'audio/webm';
        $map = [
            'audio/webm' => 'webm',
            'audio/ogg' => 'ogg',
            'audio/mp4' => 'm4a',
            'audio/x-m4a' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
            'audio/aac' => 'aac',
            'audio/amr' => 'amr',
        ];
        if ($ext === '' && isset($map[$mime])) {
            $ext = $map[$mime];
        }
        $allow = ['webm', 'ogg', 'wav', 'mp3', 'm4a', 'mp4', 'aac', 'amr'];
        if ($ext !== '' && !in_array($ext, $allow, true)) {
            return app('json')->fail('录音格式不支持，请重试');
        }

        $key = trim((string)env('ASR_API_KEY', ''));
        if ($key === '') {
            return app('json')->fail('语音服务未配置，请直接输入文字');
        }
        $base = rtrim((string)(env('ASR_BASE_URL', '') ?: 'https://api.siliconflow.cn'), '/');
        $model = (string)(env('ASR_MODEL', '') ?: 'FunAudioLLM/SenseVoiceSmall');
        $url = (strpos($base, '/v1') !== false ? $base : $base . '/v1') . '/audio/transcriptions';

        $filename = 'voice.' . ($ext !== '' ? $ext : 'webm');
        $post = [
            'file' => new \CURLFile($file->getRealPath(), $mime, $filename),
            'model' => $model,
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
        ]);
        $res = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) {
            return app('json')->fail('语音识别服务连接失败，请稍后重试或直接输入文字');
        }
        $json = json_decode((string)$res, true);
        if ($httpCode !== 200) {
            $msg = '';
            if (is_array($json)) {
                $msg = (string)($json['message'] ?? ($json['error']['message'] ?? ''));
            }
            if ($msg === '') {
                $msg = $curlErr !== '' ? $curlErr : ('HTTP ' . $httpCode);
            }
            return app('json')->fail('语音识别失败：' . mb_substr($msg, 0, 80));
        }
        $text = '';
        if (is_array($json)) {
            $text = (string)($json['text'] ?? ($json['result'] ?? ''));
        }
        $text = trim($text);
        if ($text === '') {
            return app('json')->fail('没有识别到语音内容，请靠近麦克风重试');
        }

        Cache::set($hourKey, (int)Cache::get($hourKey, 0) + 1, 3600);
        Cache::set($dayKey, (int)Cache::get($dayKey, 0) + 1, 86400);

        return app('json')->success('识别成功', ['text' => mb_substr($text, 0, 2000)]);
    }
}
