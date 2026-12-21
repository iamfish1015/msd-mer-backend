<?php
// +----------------------------------------------------------------------
// | 每食达二开：通知模板渲染器（P0 · 1.0.267）
// | 规则：
// |   1) 只允许「全局白名单 ∩ 事件 allowed_vars」中的 {var} / #{var}；
// |   2) 手机号/证件号/银行卡/密码/token/openid 等敏感变量一律拒绝；
// |   3) 站内标题/正文渲染时做 strip_tags + HTML 转义 + 手机号/证件号脱敏；
// |   4) 链接只允许站内路径（/pages/ /admin/ /merchant/ /sp/），非法链接返回空串；
// |   5) 未知变量替换为空串并记录到返回数组（便于 verify/测试发现模板错误）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

class NoticeTemplateRenderer
{
    /** 模板变量全局白名单（与事件 allowed_vars 取交集） */
    const GLOBAL_VARS = [
        'event_key', 'biz_id', 'biz_type',
        'apply_id', 'apply_no', 'mer_name', 'mer_id', 'submit_time', 'resubmit_count',
        'reason', 'items', 'return_stage', 'stage_name', 'return_time', 'reject_time',
        'audit_time', 'login_hint',
        'product_id', 'product_name', 'op_time',
        // 商品审核人（2026-12-21）：审核结果通知正文「审核人：姓名（角色）· 时间」所需
        'audit_admin_name', 'audit_role_text',
        // AI 内容巡检（2026-12-20 F1/F2）：通知标题/正文/去重键所需；均为通用非敏感语义
        'score', 'issue_summary', 'content_version', 'grade',
        'order_id', 'order_sn', 'order_no', 'amount', 'net_amount', 'pay_time',
        'delivery_time', 'delivery_text', 'delivery_name', 'delivery_no', 'address',
        'aftersale_id', 'aftersale_type', 'result', 'receipt_time',
        'rfq_id', 'rfq_title', 'quote_id', 'quote_amount', 'quote_time',
        'withdraw_id', 'withdraw_sn', 'deadline', 'remark', 'actor_name',
    ];

    /** 敏感变量名（含子串命中即拒绝） */
    const SENSITIVE_WORDS = [
        'phone', 'mobile', 'tel', 'idcard', 'id_card', 'id_no', 'bank', 'card_no',
        'password', 'pwd', 'token', 'openid', 'unionid', 'wechat', 'secret',
        'email', 'address', 'real_name', 'license_no', 'tax_no',
    ];

    /** 允许的站内跳转前缀 */
    const LINK_PREFIXES = ['/pages/', '/admin/', '/merchant/', '/sp/'];

    /**
     * 渲染站内标题/正文（转义 + 脱敏）
     * @return array{text:string,unknown:array,blocked:array}
     */
    public function renderText(string $tpl, array $ctx, array $allowedVars = [], int $maxLen = 500): array
    {
        $unknown = [];
        $blocked = [];
        $allowed = $this->allowedSet($allowedVars);
        $text = preg_replace_callback('/#?\{([a-zA-Z0-9_]+)\}/', function ($m) use ($ctx, $allowed, &$unknown, &$blocked) {
            $name = (string)$m[1];
            $hash = strpos((string)$m[0], '#') === 0 ? '#' : '';
            if ($this->isSensitive($name)) {
                $blocked[] = $name;
                return '';
            }
            if (!isset($allowed[$name])) {
                $unknown[] = $name;
                return '';
            }
            return $hash . $this->escapeValue($this->valueOf($ctx, $name));
        }, $tpl);
        $text = trim((string)$text);
        if ($maxLen > 0 && mb_strlen($text) > $maxLen) {
            $text = mb_substr($text, 0, $maxLen);
        }
        return ['text' => $text, 'unknown' => array_values(array_unique($unknown)), 'blocked' => array_values(array_unique($blocked))];
    }

    /**
     * 渲染跳转链接（不做 HTML 转义；仅允许站内路径）
     */
    public function renderLink(string $tpl, array $ctx, array $allowedVars = []): string
    {
        $tpl = trim($tpl);
        if ($tpl === '') return '';
        $allowed = $this->allowedSet($allowedVars);
        $link = preg_replace_callback('/#?\{([a-zA-Z0-9_]+)\}/', function ($m) use ($ctx, $allowed) {
            $name = (string)$m[1];
            if ($this->isSensitive($name) || !isset($allowed[$name])) return '';
            $v = $this->valueOf($ctx, $name);
            $v = strip_tags((string)$v);
            $v = preg_replace('/[\x00-\x1F\x7F]/u', '', $v);
            return rawurlencode($v);
        }, $tpl);
        $link = trim((string)$link);
        if ($link === '' || strpos($link, '..') !== false || strpos($link, '//') !== false) return '';
        $ok = false;
        foreach (self::LINK_PREFIXES as $p) {
            if (strpos($link, $p) === 0) { $ok = true; break; }
        }
        if (!$ok) return '';
        if (!preg_match('~^/[A-Za-z0-9_\-/.\?=&%#:]+$~', $link)) return '';
        return mb_substr($link, 0, 255);
    }

    /**
     * 渲染幂等键片段（原始值 + 安全字符清洗，不转义不 urlencode）
     */
    public function renderDedupe(string $tpl, array $ctx, array $allowedVars = []): string
    {
        $tpl = trim($tpl);
        if ($tpl === '') return '';
        $allowed = $this->allowedSet($allowedVars);
        $out = preg_replace_callback('/#?\{([a-zA-Z0-9_]+)\}/', function ($m) use ($ctx, $allowed) {
            $name = (string)$m[1];
            if ($this->isSensitive($name) || !isset($allowed[$name])) return '';
            $v = (string)$this->valueOf($ctx, $name);
            $v = preg_replace('/[^A-Za-z0-9_\-\.:]/', '_', $v);
            return trim($v, '_');
        }, $tpl);
        $out = preg_replace('/_+/', '_', (string)$out);
        return mb_substr(trim((string)$out), 0, 140);
    }

    /**
     * 渲染后校验：文本里是否残留「变量没取到值」的空洞痕迹（F1 守门用）。
     * 典型坏通知：「平台帮你检查了这份商品内容（完成度  分）：。」
     * @return string[] 命中的痕迹名（空数组=干净）
     */
    public function residualEmpty(string $text): array
    {
        $hit = [];
        if ($text === '') {
            return $hit;
        }
        // 空括号：（）/( )/【】
        if (preg_match('/(（\s*）|\(\s*\)|【\s*】)/u', $text)) {
            $hit[] = 'empty_bracket';
        }
        // 冒号/顿号后紧跟句读（摘要、理由为空）
        if (preg_match('/(：|:)\s*(。|，|；|,|;|\.)/u', $text)) {
            $hit[] = 'empty_after_colon';
        }
        // 「分」前没有数字（分数为空，如「完成度  分」）
        if (preg_match('/(?<![0-9])\s+分/u', $text)) {
            $hit[] = 'empty_score';
        }
        return $hit;
    }

    /**
     * 发送前硬校验：有空洞痕迹直接抛错（调用方捕获后不发送、记 failed）。
     * @throws \RuntimeException
     */
    public function assertNoResidualEmpty(string $text): void
    {
        $hit = $this->residualEmpty($text);
        if ($hit) {
            throw new \RuntimeException('NOTICE_TEMPLATE_RESIDUAL_EMPTY:' . implode(',', $hit));
        }
    }

    /** 对任意文本做敏感号码脱敏（手机号 11 位 / 18 位证件号；不误伤订单号/提现单号等业务编号） */
    public static function maskSensitive(string $text): string
    {
        if ($text === '') return '';
        $text = preg_replace('/(?<!\d)(1[3-9]\d)\d{4}(\d{4})(?!\d)/', '$1****$2', $text);
        $text = preg_replace('/(?<!\d)(\d{6})\d{8}(\d{3}[\dXx])(?!\d)/', '$1********$2', $text);
        return (string)$text;
    }

    /** 模板变量是否敏感（拒绝渲染） */
    public function isSensitive(string $name): bool
    {
        $n = strtolower($name);
        foreach (self::SENSITIVE_WORDS as $w) {
            if (strpos($n, $w) !== false) return true;
        }
        return false;
    }

    /** 校验模板里出现的变量是否都在白名单内（供 verify / 单测） */
    public function inspectTemplate(string $tpl, array $allowedVars = []): array
    {
        $allowed = $this->allowedSet($allowedVars);
        $unknown = [];
        $blocked = [];
        if (preg_match_all('/#?\{([a-zA-Z0-9_]+)\}/', $tpl, $ms)) {
            foreach ($ms[1] as $name) {
                if ($this->isSensitive($name)) { $blocked[] = $name; continue; }
                if (!isset($allowed[$name])) $unknown[] = $name;
            }
        }
        return ['unknown' => array_values(array_unique($unknown)), 'blocked' => array_values(array_unique($blocked))];
    }

    protected function allowedSet(array $allowedVars): array
    {
        $allowed = array_fill_keys(self::GLOBAL_VARS, true);
        $allowedVars = array_values(array_filter(array_map('trim', $allowedVars), static function ($v) {
            return $v !== '';
        }));
        if (!$allowedVars) return $allowed;
        return array_intersect_key($allowed, array_fill_keys($allowedVars, true));
    }

    protected function valueOf(array $ctx, string $name): string
    {
        if (!array_key_exists($name, $ctx)) return '';
        $v = $ctx[$name];
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $item) {
                if (is_scalar($item)) $parts[] = (string)$item;
            }
            return implode('、', $parts);
        }
        if (is_bool($v)) return $v ? '1' : '0';
        if ($v === null) return '';
        return is_scalar($v) ? (string)$v : '';
    }

    protected function escapeValue(string $v): string
    {
        $v = strip_tags($v);
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
        $v = self::maskSensitive((string)$v);
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
