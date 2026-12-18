<?php
/**
 * EdgeUpdates + FetchGate: with the Edge feed down and the cache expired, one request pays for one failed
 * fetch, the stale list is served, and nobody retries for a minute. One page render asks once per channel
 * and must resolve the list once.
 * Standalone: fake Redis and HTTP client, cache file in the system temp directory.
 * Run: php -n tests/EdgeFetchGateTest.php
 */
declare(strict_types=1);

namespace {
    class Redis
    {
        public array $keys = [];
        public function set($key, $value, $opts = null) {
            if (isset($this->keys[$key])) { return false; }
            $this->keys[$key] = $opts['EX'] ?? -1;
            return true;
        }
        public function del($key) { unset($this->keys[$key]); return 1; }
        public function expire($key, $ttl) { if (isset($this->keys[$key])) { $this->keys[$key] = $ttl; } return true; }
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
    require dirname(__DIR__) . '/xenforo-addon/Service/FetchGate.php';
    require dirname(__DIR__) . '/xenforo-addon/Service/EdgeUpdates.php';

    use WindowsBuilds\Service\EdgeUpdates;

    $fail = static function (string $why): void { fwrite(STDERR, "FAIL: $why\n"); exit(1); };
    $cache = tempnam(sys_get_temp_dir(), 'wb_edge_');
    register_shutdown_function(static fn() => @unlink($cache));
    $service = static function () use ($cache): EdgeUpdates {
        $s = new EdgeUpdates();
        (new ReflectionProperty(EdgeUpdates::class, 'cacheFile'))->setValue($s, $cache);
        return $s;
    };
    $stale = [['Product' => 'Stable', 'Releases' => [['ProductVersion' => '141.0.1', 'Platform' => 'Windows', 'Architecture' => 'x64', 'PublishedTime' => gmdate('c')]]]];
    $expire = static fn() => file_put_contents($cache, json_encode(['timestamp' => 0, 'data' => $stale]));
    $key = 'wf_builds:edge_fetch_lock';

    // 1. Feed down, cache expired: the stale list, one request, and the gate shut for a minute.
    $expire();
    $redis = \WindowsForum\SharedRedis::$redis = new Redis;
    \GuzzleHttp\Client::$next = new \RuntimeException('cURL error 28: Operation timed out');
    $edge = $service();
    foreach (['Stable', 'Beta', 'Dev', 'Canary'] as $channel) { $edge->getChannelBuilds($channel); }
    if (\GuzzleHttp\Client::$requests !== 1) { $fail('four channel reads in one render must make one fetch attempt, made ' . \GuzzleHttp\Client::$requests); }
    if (count($edge->getChannelBuilds('Stable')) !== 1) { $fail('a failed refresh must serve the stale list'); }
    if (($redis->keys[$key] ?? null) !== 60) { $fail('a failed refresh must keep the gate shut for 60 s'); }

    // 2. The next request inside that minute serves stale without calling the feed.
    $before = \GuzzleHttp\Client::$requests;
    if (count($service()->getChannelBuilds('Stable')) !== 1) { $fail('a request during the back-off must serve the stale list'); }
    if (\GuzzleHttp\Client::$requests !== $before) { $fail('a request during the back-off must not call the feed'); }

    // 3. A good refresh writes the cache and opens the gate.
    $expire();
    $redis = \WindowsForum\SharedRedis::$redis = new Redis;
    \GuzzleHttp\Client::$next = json_encode([['Product' => 'Beta', 'Releases' => [['ProductVersion' => '142.0.1', 'Platform' => 'Windows', 'Architecture' => 'x64', 'PublishedTime' => gmdate('c')]]]]);
    $fresh = $service()->getLatestBuilds();
    if (count($fresh) !== 2) { $fail('a good refresh must merge the new product with the cached one'); }
    if (isset($redis->keys[$key])) { $fail('a good refresh must open the gate'); }
    if ((json_decode((string) file_get_contents($cache), true)['timestamp'] ?? 0) < time() - 5) { $fail('a good refresh must rewrite the cache file'); }

    // 4. Without Redis the gate is open.
    \WindowsForum\SharedRedis::$redis = null;
    if (!\WindowsBuilds\Service\FetchGate::enter('edge')) { $fail('without Redis the gate must be open'); }
    echo "EdgeFetchGateTest: all assertions passed\n";
}
