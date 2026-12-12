<?php
/** Run with php tests/BuildKbTemplateTest.php /path/to/xf. No database or web service. */
declare(strict_types=1);

$root = $argv[1] ?? getenv('XF_ROOT');
if (!$root || !is_file($root . '/src/XF.php')) {
    throw new InvalidArgumentException('Pass the path to an existing XenForo installation.');
}
require $root . '/src/XF.php';
XF::bootstrap($root);
XF::standardizeEnvironment();
require $root . '/src/vendor/autoload.php';

$app = new XF\Pub\App(new XF\Container());
XF::setApp($app);
$container = $app->container();
$container['config'] = $container['config.default'];
$container['extension'] = static fn() => new XF\Extension();
$container['db'] = static fn() => new class([], true) extends XF\Db\Mysqli\Adapter {
    public function getConnection() { throw new LogicException('No database in this test.'); }
};

$xml = simplexml_load_file(dirname(__DIR__) . '/xenforo-addon/_data/templates.xml');
$source = (string) $xml->xpath('//template[@title="windowsbuilds_build"]')[0];
$compiler = new XF\Template\Compiler();
$compiler->compile($source);
$lines = array_filter(explode("\n", $source), static fn($line) => str_contains($line, '$b.kb_url'));
if (count($lines) !== 3) {
    throw new RuntimeException('The three KB display locations must be covered.');
}
$compiled = eval($compiler->compile(implode("\n", $lines)));
$renderer = $compiled["code"];
$view = new class {
    public function escape($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
};

set_error_handler(static function ($level, $message) { throw new ErrorException($message, 0, $level); });
foreach ([null, 'dead', 'catalog', 'archive'] as $state) {
    $kb = ['kb' => 'KB1234567', 'kb_link_state' => $state, 'update_type_label' => 'Preview',
           'kb_url' => $state === 'dead' ? null : 'https://example.test/update'];
    if ($state === null) { unset($kb["kb_link_state"]); }
    $out = $renderer($view, ['b' => $kb]);
    $expected = $state === 'dead' ? 0 : ($state === null ? 3 : 2);
    if (substr_count($out, '<a href="https://example.test/update"') !== $expected
        || str_contains($out, 'href=""') || substr_count($out, 'KB1234567') < 2
        || !str_contains($out, 'Preview') || ($state && str_contains($out, "Microsoft's release notes"))) {
        throw new RuntimeException('Incorrect KB links for ' . ($state ?? 'ordinary article'));
    }
}
echo "Build template and four KB destinations passed\n";
