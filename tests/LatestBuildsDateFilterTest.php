<?php
/**
 * LatestBuilds::fetchBuilds(): the 30-day and month/year filters go by Microsoft's release date when a record
 * has one, else by the day UUP Dump listed it. A build listed again months later is not a recent release.
 * Standalone: temporary build list and release catalog, no network.
 * Run: php -n tests/LatestBuildsDateFilterTest.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/xenforo-addon/Service/ReleaseClassifier.php';
require dirname(__DIR__) . '/xenforo-addon/Widget/LatestBuilds.php';

use WindowsBuilds\Widget\LatestBuilds;

$fail = static function (string $why): void { fwrite(STDERR, "FAIL: $why\n"); exit(1); };
$list = tempnam(sys_get_temp_dir(), 'wb_uup_');
$catalog = tempnam(sys_get_temp_dir(), 'wb_ms_');
register_shutdown_function(static function () use ($list, $catalog): void { @unlink($list); @unlink($catalog); });

$record = static fn(string $title, string $build): array => [
    'title' => "$title ($build)", 'build' => $build, 'arch' => 'amd64', 'created' => time() - 3600, 'uuid' => $build,
];
$server = 'Windows Server 2019';
file_put_contents($list, json_encode(['timestamp' => time(), 'response' => ['response' => ['builds' => [
    $record($server, '17763.8027'),          // released long ago, listed again an hour ago
    $record($server, '17763.9001'),          // released yesterday
    $record($server, '17763.9002'),          // not in Microsoft's table
    $record('.NET Framework 4.8 for ' . $server, '17763.8027'), // shares the number, has no release date of its own
]]]]));
file_put_contents($catalog, json_encode(['schema_version' => 1, 'sources' => ['windowsserver' => ['builds' => [
    '17763.8027' => ['tag' => '2019', 'release_date' => '2024-02-29'],
    '17763.9001' => ['tag' => '2019', 'release_date' => gmdate('Y-m-d', time() - 86400)],
]]]]));
putenv('MICROSOFT_RELEASES_FILE=' . $catalog);
(new ReflectionProperty(LatestBuilds::class, 'cacheFile'))->setValue(null, $list);

$titles = static function (string $month, string $year, bool $rolling) use ($server): array {
    return array_column(LatestBuilds::fetchBuilds($server, 'amd64', $month, $year, $rolling)['builds'], 'title');
};
$old = "$server (17763.8027)";
$dotnet = ".NET Framework 4.8 for $server (17763.8027)";
$recent = ["$server (17763.9001)", "$server (17763.9002)", $dotnet];

if ($titles('All', 'All', false) !== [$old, ...$recent]) { $fail('no date filter must list every build'); }
if ($titles('Last 30 Days', gmdate('Y'), true) !== $recent) { $fail('the rolling window must leave out a build Microsoft released before it'); }
if ($titles('February', '2024', false) !== [$old]) { $fail('a month must find the build Microsoft released in it'); }
if ($titles('All', gmdate('Y'), false) === [$old, ...$recent]) { $fail('a year must not match on the listing date alone'); }

$first = array_values(LatestBuilds::fetchBuilds($server, 'amd64', 'February', '2024', false)['builds'])[0];
if ([$first['month'], $first['year'], $first['release_date']] !== ['February', '2024', '2024-02-29']) { $fail('month and year must name the release date'); }
echo "LatestBuildsDateFilterTest: all assertions passed\n";
