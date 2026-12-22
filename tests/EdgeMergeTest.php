<?php
/**
 * EdgeUpdates refresh: details Microsoft adds to a release that is already cached (CVEs, downloads) must
 * replace the cached copy, enterprise must win over consumer, and releases the feeds dropped must stay.
 * Standalone: fake HTTP client, no Redis, cache file in the system temp directory.
 * Run: php -n tests/EdgeMergeTest.php
 */
declare(strict_types=1);

namespace WindowsForum {
    class SharedRedis { public static function raw() { return null; } }
}

namespace GuzzleHttp {
    class Client
    {
        public static array $byUrl = [];
        public function __construct(array $config = []) {}
        public function get($url)
        {
            return new class(json_encode(self::$byUrl[$url])) {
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

    $release = static fn(string $version, int $id, array $cves = [], array $artifacts = [], string $age = '-1 day'): array => [
        'ProductVersion' => $version, 'Platform' => 'Windows', 'Architecture' => 'x64', 'ReleaseId' => $id,
        'PublishedTime' => gmdate('Y-m-d\TH:i:s', strtotime($age)), 'CVEs' => $cves, 'Artifacts' => $artifacts,
    ];
    $stable = static fn(array ...$releases): array => [['Product' => 'Stable', 'Releases' => $releases]];

    file_put_contents($cache, json_encode(['timestamp' => 0, 'data' => $stable(
        $release('150.0.2', 2),
        $release('150.0.1', 1, ['CVE-OLD']),
        $release('100.0.1', 9, [], [], '-3 years'),
    )]));
    \GuzzleHttp\Client::$byUrl = [
        'https://edgeupdates.microsoft.com/api/products?view=enterprise' => $stable($release('150.0.2', 2, ['CVE-NEW'], [['ArtifactName' => 'msi']])),
        'https://edgeupdates.microsoft.com/api/products' => $stable($release('150.0.2', 2, ['CVE-CONSUMER']), $release('150.0.3', 3)),
    ];

    $service = new EdgeUpdates();
    (new ReflectionProperty(EdgeUpdates::class, 'cacheFile'))->setValue($service, $cache);
    $result = $service->getLatestBuilds();
    $byVersion = array_column($result[0]['Releases'], null, 'ProductVersion');

    if (count($result) !== 1) { $fail('one product must stay one product'); }
    if ($byVersion['150.0.2']['CVEs'] !== ['CVE-NEW']) { $fail('a cached release must take the CVEs of the fresh enterprise record'); }
    if (count($byVersion['150.0.2']['Artifacts']) !== 1) { $fail('a cached release must take downloads added later'); }
    if (($byVersion['150.0.1']['CVEs'] ?? null) !== ['CVE-OLD']) { $fail('a release the feeds no longer list must be kept'); }
    if (!isset($byVersion['150.0.3'])) { $fail('a release only the consumer feed lists must be added'); }
    if (isset($byVersion['100.0.1'])) { $fail('history past the retention window must still be dropped'); }
    if (array_keys($byVersion) !== ['150.0.3', '150.0.2', '150.0.1']) { $fail('releases must stay newest first'); }
    if (json_decode((string) file_get_contents($cache), true)['data'] !== $result) { $fail('the cache file must hold the merged list'); }
    echo "EdgeMergeTest: all assertions passed\n";
}
