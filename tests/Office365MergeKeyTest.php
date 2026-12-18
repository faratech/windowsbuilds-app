<?php
/**
 * windowsforum#1410: the Office build cache is shared with the Python backend, which writes a lean
 * record shape ({build, version, channel, releaseDate}). The PHP merge must key both shapes the same
 * way (build + channel), so a lean row never survives next to the full PHP row for the same build,
 * and two lean rows of one version are never collapsed into one.
 * Standalone: no XenForo, network or cache file. Run: php -n tests/Office365MergeKeyTest.php; echo $?
 */
declare(strict_types=1);

require dirname(__DIR__) . '/xenforo-addon/Service/Office365.php';

$fail = 0;
$check = function (bool $ok, string $name) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
};

$ref = new ReflectionClass(\WindowsBuilds\Service\Office365::class);
$service = $ref->newInstanceWithoutConstructor();
$keyOf = $ref->getMethod('getBuildKey');
$merge = $ref->getMethod('mergeBuildsWithHistory');

$day = 86400;
$iso = fn (int $ts): string => gmdate('Y-m-d\TH:i:s.000\Z', $ts);
$full = function (string $build, string $version, string $channel, string $channelName, int $ts) use ($iso): array {
    return ['uuid' => md5($build . $channel), 'build_number' => $build, 'version' => $version, 'channel' => $channel,
        'channel_name' => $channelName, 'pub_time' => $iso($ts), 'release_date_timestamp' => $ts, 'created_timestamp' => $ts];
};
$lean = function (string $build, string $version, string $channel, int $ts) use ($iso): array {
    return ['id' => '', 'title' => "Build $build", 'build' => $build, 'version' => $version, 'channel' => $channel,
        'build_type' => 'release', 'releaseDate' => $iso($ts), 'latest' => false];
};

$now = time();
$a = $full('20729.20052', '2612', 'Current Channel (Preview)', 'InsiderSlow', $now - 8 * $day);
$b = $full('20625.20204', '2611', 'Monthly Enterprise Channel', 'MonthlyEnterprise', $now - 10 * $day);
$cache = [
    $a, $b,
    $lean('20729.20052', '2612', 'Current Channel (Preview)', $now - 8 * $day),
    $lean('20625.20204', '2611', 'Monthly Enterprise Channel', $now - 10 * $day),
    $lean('20625.20100', '2611', 'Current Channel', $now - 20 * $day),
    $lean('20625.20150', '2611', 'Current Channel', $now - 15 * $day),
];

// getLatestBuilds() hands the cached rows to the merge as they are on disk.
$existing = fn (array $rows): array => $rows;
$source = (string) file_get_contents(dirname(__DIR__) . '/xenforo-addon/Service/Office365.php');
$check(strpos($source, "\$existingBuilds = (\$cacheData && is_array(\$cacheData['data'] ?? null)) ? \$cacheData['data'] : [];") !== false,
    'getLatestBuilds passes the cached rows to the merge without keying them first');
$pairs = function (array $rows): array {
    return array_map(fn ($r) => ($r['build_number'] ?? $r['build'] ?? '') . ' | ' . $r['channel'], $rows);
};

$check($keyOf->invoke($service, $cache[2]) === $keyOf->invoke($service, $a), 'a lean row and the full row for the same build and channel share a key');
$check($keyOf->invoke($service, $cache[4]) !== $keyOf->invoke($service, $cache[5]), 'two lean rows of one version but different builds get different keys');

// 1. Fresh CAB parse carries A and B.
$merged = $merge->invoke($service, $existing($cache), [$a, $b]);
$p = $pairs($merged);
$check(count($p) === count(array_unique($p)), 'no (build, channel) is listed twice after a merge: ' . json_encode($p));
$check(in_array('20625.20100 | Current Channel', $p, true) && in_array('20625.20150 | Current Channel', $p, true), 'distinct lean builds sharing a version both survive');
$check(count($merged) === 4, 'merge keeps exactly A, B and the two distinct lean builds (got ' . count($merged) . ')');

// 2. A build that left the CAB: the full record wins over its lean twin, whatever the cache order.
foreach ([$cache, array_reverse($cache)] as $i => $order) {
    $merged = $merge->invoke($service, $existing($order), [$b]);
    $rowsA = array_values(array_filter($merged, fn ($r) => ($r['build_number'] ?? $r['build'] ?? '') === '20729.20052'));
    $check(count($rowsA) === 1 && !empty($rowsA[0]['build_number']), "order $i: a build no longer in the CAB keeps one row, the full PHP record");
}

echo $fail ? "$fail failure(s)\n" : "all ok\n";
exit($fail ? 1 : 0);
