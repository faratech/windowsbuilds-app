<?php
/**
 * Download links for non-ISO Windows packages (.NET Framework and OOBE/Setup)
 * plus 27H2 and Insider sub-base tag parity in ReleaseClassifier.
 * Standalone: no XenForo bootstrap or network required.
 * Run: php tests/DotnetDownloadLinkTest.php
 */
declare(strict_types=1);

namespace XF\Mvc {
    if (!class_exists(ParameterBag::class)) {
        class ParameterBag {}
    }
}
namespace XF\Pub\Controller {
    if (!class_exists(AbstractController::class)) {
        abstract class AbstractController {}
    }
}
namespace {
    require dirname(__DIR__) . '/xenforo-addon/Service/ReleaseClassifier.php';
    require dirname(__DIR__) . '/xenforo-addon/Pub/Controller/Builds.php';

    use WindowsBuilds\Pub\Controller\Builds;
    use WindowsBuilds\Service\ReleaseClassifier;

    $fail = static function (string $why): void {
        fwrite(STDERR, "FAIL: $why\n");
        exit(1);
    };
    $assert = static function (bool $cond, string $why) use ($fail): void {
        if (!$cond) {
            $fail($why);
        }
    };

    $builds = new class extends Builds {
        public function __construct() {}
        public function link(array $build): string
        {
            return $this->buildLinkForBuild($build);
        }
    };

    $uuid = '7301e1e6-746b-42f5-9c53-f78f7890380d';

    $assert(
        $builds->link([
            'title' => '.NET Framework Security Update for Windows 11 - KB5137299 (26300.10011)',
            'kind' => 'dotnet',
            'uuid' => $uuid,
        ]) === 'https://www.catalog.update.microsoft.com/Search.aspx?q=KB5137299',
        '.NET update with KB must link to Microsoft Update Catalog'
    );
    $assert(
        $builds->link([
            'title' => '.NET Framework Security Update for Windows 11 (9333.2)',
            'kind' => 'dotnet',
            'uuid' => $uuid,
        ]) === "https://uupdump.net/findfiles.php?id={$uuid}",
        'KB-less .NET update must link to UUP Dump findfiles.php'
    );
    $assert(
        $builds->link([
            'title' => 'OOBE Update for Windows 11 - KB5130475 (26300.9792)',
            'kind' => 'cumulative',
            'uuid' => $uuid,
        ]) === "https://uupdump.net/findfiles.php?id={$uuid}",
        'OOBE update must link to UUP Dump findfiles.php'
    );
    $assert(
        $builds->link([
            'title' => 'Windows 11, version 26H2 (26300.10253)',
            'kind' => 'cumulative',
            'uuid' => $uuid,
        ]) === "https://uupdump.net/selectlang.php?id={$uuid}",
        'Regular OS build must link to UUP Dump selectlang.php'
    );

    $catalog = tempnam(sys_get_temp_dir(), 'wb_cat_');
    register_shutdown_function(static function () use ($catalog): void { @unlink($catalog); });
    file_put_contents($catalog, json_encode([
        'schema_version' => 1,
        'sources' => [
            'windows11' => ['bases' => ['26300' => '26H2', '28000' => '26H1'], 'lines' => [], 'builds' => []],
            'flights' => ['flights' => [
                '29728.1002' => [['channel' => 'experimental', 'branch' => 'Future Platforms', 'tag' => null, 'release_date' => '2026-12-14']],
            ]],
        ],
    ]));
    putenv('MICROSOFT_RELEASES_FILE=' . $catalog);

    $assert(
        ReleaseClassifier::versionTag('windows11', 'Windows 11 Insider Preview 29728.1002 (rs_prerelease)', '29728.1002') === '27H2',
        'Windows 11 29728.1002 must resolve to 27H2'
    );
    $assert(
        ReleaseClassifier::versionTag('windowsserver', 'Windows Server Insider Preview 29716.1001 (rs_flight)', '29716.1001') === null,
        'Windows Server 29716.1001 must stay untagged'
    );
    $assert(
        ReleaseClassifier::versionTag('windows11', 'Windows 11 Insider Preview (26320.10270)', '26320.10270') === '26H2',
        'Windows 11 26320.10270 must resolve to 26H2'
    );
    $assert(
        ReleaseClassifier::versionTag('windows11', 'Windows 11 Insider Preview (28020.3805)', '28020.3805') === '26H1',
        'Windows 11 28020.3805 must resolve to 26H1'
    );
    $assert(
        in_array('27H2', ReleaseClassifier::routableLineTags('windows11'), true),
        'routableLineTags(windows11) must include 27H2'
    );

    echo "DotnetDownloadLinkTest: all assertions passed\n";
}
