<?php
/**
 * LatestBuilds::fetchLatestData(): when the upstream build list cannot be fetched, the fetch lock stays for a
 * minute, so only one request pays the 15 s timeout and the rest serve the stale copy at once.
 * Standalone: fake Redis and HTTP client, failure paths only (a success would write the real cache file).
 * Run: php -n tests/LatestBuildsFetchBackoffTest.php
 */
declare(strict_types=1);

namespace {
    class Redis
    {
        public array $calls = [];
        public array $keys = [];
        public function set($key, $value, $opts = null) {
            $this->calls[] = ['set', $key, $opts];
            if (isset($this->keys[$key])) { return false; }
            $this->keys[$key] = $opts['EX'] ?? -1;
            return true;
        }
        public function del($key) { $this->calls[] = ['del', $key]; unset($this->keys[$key]); return 1; }
        public function expire($key, $ttl) { $this->calls[] = ['expire', $key, $ttl]; if (isset($this->keys[$key])) { $this->keys[$key] = $ttl; } return true; }
    }
}

namespace WindowsForum {
    class SharedRedis { public static $redis; public static function raw() { return self::$redis; } }
}

namespace GuzzleHttp {
    class Client
    {
        public static int $requests = 0;
        public static $next;
        public function __construct(array $config = []) {}
        public function get($url)
        {
            self::$requests++;
            if (self::$next instanceof \Throwable) { throw self::$next; }
            $body = (string) self::$next;
            return new class($body) {
                public function __construct(private string $body) {}
                public function getBody() { return $this; }
                public function getContents() { return $this->body; }
            };
        }
    }
}

namespace {
    require dirname(__DIR__) . '/xenforo-addon/Widget/LatestBuilds.php';

    $fail = static function (string $why): void { fwrite(STDERR, "FAIL: $why\n"); exit(1); };
    $fetch = new ReflectionMethod(\WindowsBuilds\Widget\LatestBuilds::class, 'fetchLatestData');
    $key = 'wf_builds:uupdump_fetch_lock';
    $ops = static fn(Redis $r): array => array_map(static fn($c) => $c[0], $r->calls);

    // 1. The upstream times out: null, and the lock is kept for a minute, not deleted.
    $redis = \WindowsForum\SharedRedis::$redis = new Redis;
    \GuzzleHttp\Client::$next = new \RuntimeException('cURL error 28: Operation timed out');
    if ($fetch->invoke(null) !== null) { $fail('a failed fetch must return null'); }
    if (in_array('del', $ops($redis), true)) { $fail('a failed fetch must not release the lock'); }
    if (($redis->keys[$key] ?? null) !== 60) { $fail('a failed fetch must leave the lock with a 60 s expiry, got ' . var_export($redis->keys[$key] ?? null, true)); }

    // 2. While that lock is held, the next request does not call the upstream at all.
    $before = \GuzzleHttp\Client::$requests;
    if ($fetch->invoke(null) !== null) { $fail('a request during the back-off must return null'); }
    if (\GuzzleHttp\Client::$requests !== $before) { $fail('a request during the back-off must not call the upstream'); }

    // 3. An answer that is not the expected JSON is a failed fetch too.
    $redis = \WindowsForum\SharedRedis::$redis = new Redis;
    \GuzzleHttp\Client::$next = '<html>502 Bad Gateway</html>';
    if ($fetch->invoke(null) !== null) { $fail('a non-JSON answer must return null'); }
    if (in_array('del', $ops($redis), true) || ($redis->keys[$key] ?? null) !== 60) { $fail('a non-JSON answer must keep the lock for 60 s'); }

    // 3b. Valid JSON whose builds are all placeholders is a failed fetch: nothing is written (a write would
    //     have replaced the real cache file, so reaching the end of this case without one is the assertion).
    $placeholder = ['title' => 'UNKNOWN', 'build' => 'UNKNOWN', 'arch' => 'UNKNOWN', 'created' => null, 'uuid' => 'x'];
    $real = ['title' => 'Windows 11, version 25H2 (26200.7462) amd64', 'build' => '26200.7462', 'arch' => 'amd64', 'created' => 1765000000, 'uuid' => 'y'];
    $usable = [\WindowsBuilds\Widget\LatestBuilds::class, 'isUsableBuildList'];
    if ($usable(['response' => ['builds' => array_fill(0, 50, $placeholder)]])) { $fail('an all-placeholder list is not usable'); }
    if ($usable(['response' => ['builds' => []]]) || $usable(['error' => 'x'])) { $fail('an empty or missing list is not usable'); }
    if (!$usable(['response' => ['builds' => [$real, $real, $placeholder]]])) { $fail('a list that is mostly real builds is usable'); }
    if (!$usable(['response' => ['builds' => ['k' => $real]]])) { $fail('a keyed list of real builds is usable'); }
    $redis = \WindowsForum\SharedRedis::$redis = new Redis;
    \GuzzleHttp\Client::$next = json_encode(['response' => ['builds' => array_fill(0, 50, $placeholder)]]);
    if ($fetch->invoke(null) !== null) { $fail('an all-placeholder answer must return null'); }
    if (in_array('del', $ops($redis), true) || ($redis->keys[$key] ?? null) !== 60) { $fail('an all-placeholder answer must keep the lock for 60 s'); }
    if (!preg_match('/!self::isUsableBuildList\(\$decodedResponse\)\) \{\s*return null;\s*\}.*writeJsonFileAtomic/s', (string) file_get_contents(dirname(__DIR__) . '/xenforo-addon/Widget/LatestBuilds.php'))) { $fail('the usability check must come before the cache write'); }

    // 4. A successful fetch still releases the lock (checked in the source: running it would write the cache file).
    $source = (string) file_get_contents(dirname(__DIR__) . '/xenforo-addon/Widget/LatestBuilds.php');
    $body = substr($source, (int) strpos($source, 'private static function fetchLatestData'), 2600);
    if (!preg_match('/writeJsonFileAtomic\(\$cacheFile, \$cacheData\);\s*\$fetched = true;\s*return/', $body)) { $fail('success must be recorded after the cache file is written'); }
    if (!preg_match('/if \(\$fetched\) \{\s*\$redis->del\(\$lockKey\);\s*\} else \{\s*\$redis->expire\(\$lockKey, self::FETCH_RETRY_AFTER\);/', $body)) { $fail('the lock must be released on success and kept on failure'); }
    echo "LatestBuildsFetchBackoffTest: all assertions passed\n";
}
