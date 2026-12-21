<?php

declare(strict_types=1);

namespace crmeb\services\ai;

use InvalidArgumentException;
use JsonException;
use think\swoole\response\Iterator as IteratorResponse;
use Traversable;

/**
 * Minimal SSE response adapter for merchant AI chat streams.
 * Think-Swoole writes each yielded string directly to the HTTP response.
 */
final class SseResponse extends IteratorResponse
{
    public const CONTENT_TYPE = 'text/event-stream; charset=utf-8';

    /**
     * @param iterable|callable $source
     * @param callable|null $isDisconnected
     * @param callable|null $isStopped
     * @param callable|null $onCancelled
     * @param array<string, string> $headers
     */
    public static function from(
        $source,
        ?callable $isDisconnected = null,
        ?callable $isStopped = null,
        ?callable $onCancelled = null,
        bool $requireStart = true,
        array $headers = [],
        bool $strictPayload = false
    ): self {
        $response = new self(self::encodeEvents($source, $isDisconnected, $isStopped, $onCancelled, $requireStart));
        $response->code(200);
        $response->header(array_merge([
            'Content-Type' => self::CONTENT_TYPE,
            'Cache-Control' => 'no-cache, private',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ], $headers));
        return $response;
    }

    /**
     * @param iterable|callable $source
     * @return Traversable<int, string>
     * @throws JsonException
     */
    private static function encodeEvents($source, ?callable $isDisconnected, ?callable $isStopped, ?callable $onCancelled, bool $requireStart): Traversable
    {
        $events = is_callable($source) ? $source() : $source;
        if (!$events instanceof Traversable && !is_array($events)) {
            throw new InvalidArgumentException('SSE event source must return an iterable');
        }

        $started = false;
        foreach ($events as $payload) {
            if (($isStopped && $isStopped()) || ($isDisconnected && $isDisconnected())) {
                if ($onCancelled !== null) {
                    $onCancelled();
                }
                break;
            }
            if (!is_array($payload) || trim((string)($payload['event'] ?? '')) === '') {
                throw new InvalidArgumentException('SSE event payload must include an event name');
            }
            if (!$started && $requireStart && !in_array($payload['event'], ['start', 'error'], true)) {
                throw new InvalidArgumentException('The first SSE event must be start or error');
            }
            $started = true;
            yield 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n\n";
            if (in_array($payload['event'], ['done', 'error', 'confirm'], true)) {
                break;
            }
        }
    }
}
