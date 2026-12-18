<?php
/**
 * Sitemap::worthReplacing(): a sitemap generated while the build list is unusable has no build permalinks and
 * must not replace a published one that has them.
 * Standalone. Run: php -n tests/SitemapFloorTest.php
 */
declare(strict_types=1);

namespace XF\Service { abstract class AbstractService {} }

namespace {
    require dirname(__DIR__) . '/xenforo-addon/Service/Sitemap.php';

    $fail = static function (string $why): void { fwrite(STDERR, "FAIL: $why\n"); exit(1); };
    $worth = [\WindowsBuilds\Service\Sitemap::class, 'worthReplacing'];
    $shell = '<url><loc>https://windowsforum.com/builds/</loc></url><url><loc>https://windowsforum.com/builds/windows11/24h2/</loc></url>';
    $full = $shell . '<url><loc>https://windowsforum.com/builds/windows11/26100.9278/</loc></url>';

    if ($worth($shell, $full)) { $fail('a sitemap without permalinks must not replace one with permalinks'); }
    if (!$worth($full, $shell)) { $fail('a sitemap with permalinks replaces one without'); }
    if (!$worth($full, $full)) { $fail('a sitemap with permalinks replaces one with permalinks'); }
    if (!$worth($shell, '')) { $fail('with nothing published, any sitemap is written'); }
    if (!$worth($shell, $shell)) { $fail('with no permalinks published, the new one is written'); }
    echo "SitemapFloorTest: all assertions passed\n";
}
