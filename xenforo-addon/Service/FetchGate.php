<?php

namespace WindowsBuilds\Service;

/**
 * One upstream refresh per feed at a time, and none for a minute after a failed one.
 *
 * Without it, once a cache file expires and the upstream is down, every uncached render waits out the
 * HTTP timeout before it falls back to the stale copy (Edge: twice 15 s; Office: a CAB download and an
 * extraction). Without Redis the gate is open and the caller behaves as before.
 */
class FetchGate
{
    /** Seconds before another request may retry a feed after a failed fetch. */
    public const RETRY_AFTER = 60;

    /** Longest a refresh may hold the gate before another request may try. */
    private const HOLD = 120;

    /** True when this request may fetch $feed. False: serve the stale copy. */
    public static function enter(string $feed): bool
    {
        $redis = self::redis();
        if (!$redis) {
            return true;
        }
        try {
            return (bool) $redis->set(self::key($feed), getmypid(), ['NX', 'EX' => self::HOLD]);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** Opens the gate after a good fetch; keeps it shut for RETRY_AFTER seconds after a failed one. */
    public static function leave(string $feed, bool $fetched): void
    {
        $redis = self::redis();
        if (!$redis) {
            return;
        }
        try {
            if ($fetched) {
                $redis->del(self::key($feed));
            } else {
                $redis->expire(self::key($feed), self::RETRY_AFTER);
            }
        } catch (\Throwable $e) {
        }
    }

    private static function key(string $feed): string
    {
        return 'wf_builds:' . $feed . '_fetch_lock';
    }

    private static function redis(): ?\Redis
    {
        return class_exists(\WindowsForum\SharedRedis::class) ? \WindowsForum\SharedRedis::raw() : null;
    }
}
