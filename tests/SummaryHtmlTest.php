<?php
/** Run with php tests/SummaryHtmlTest.php. No XenForo, database or web service. */
declare(strict_types=1);

namespace XF\Pub\Controller {
    if (!class_exists(AbstractController::class, false)) {
        abstract class AbstractController {}
    }
}

namespace {
    require dirname(__DIR__) . '/xenforo-addon/Pub/Controller/Builds.php';

    $render = [\WindowsBuilds\Pub\Controller\Builds::class, 'summaryToHtml'];
    $failures = 0;
    $check = static function (string $name, string $input, string $expected) use ($render, &$failures): void {
        $actual = $render($input);
        if ($actual !== $expected) {
            $failures++;
            fwrite(STDERR, "FAIL $name\n  expected: $expected\n  actual:   $actual\n");
        }
    };
    $link = static fn (string $href, string $label): string =>
        '<a href="' . $href . '" rel="nofollow noopener" target="_blank">' . $label . '</a>';

    $check('plain', 'A summary.', '<p>A summary.</p>');
    $check('bold', 'An **Experimental** build.', '<p>An <strong>Experimental</strong> build.</p>');
    $check('code', 'Adds `~` navigation.', '<p>Adds <code>~</code> navigation.</p>');
    $check('markers inside code stay text', 'Run `dir **` then **stop**', '<p>Run <code>dir **</code> then <strong>stop</strong></p>');
    $check(
        'citation link loses the openai tag',
        'Notes. ([learn.microsoft.com](https://learn.microsoft.com/x?utm_source=openai))',
        '<p>Notes. (' . $link('https://learn.microsoft.com/x', 'learn.microsoft.com') . ')</p>'
    );
    $check(
        'other query parameters survive, escaped',
        '[catalog](https://c.example/v?updateid=1&utm_source=openai&x=2)',
        '<p>' . $link('https://c.example/v?updateid=1&amp;x=2', 'catalog') . '</p>'
    );
    $check(
        'link inside bold',
        '**See [KB5131077](https://support.microsoft.com/kb)**',
        '<p><strong>See ' . $link('https://support.microsoft.com/kb', 'KB5131077') . '</strong></p>'
    );
    $check('bare url citation is dropped', 'Fixed. (https://example.com/x?utm_source=openai)', '<p>Fixed.</p>');
    $check('unpaired markers are dropped', 'A **dangling marker and a ` tick', '<p>A dangling marker and a  tick</p>');
    $check(
        'html is escaped everywhere',
        '<script>alert(1)</script> **<b>x</b>** `<i>` [<u>l</u>](https://e.example/?a="b)',
        '<p>&lt;script&gt;alert(1)&lt;/script&gt; <strong>&lt;b&gt;x&lt;/b&gt;</strong> <code>&lt;i&gt;</code> '
            . $link('https://e.example/?a=&quot;b', '&lt;u&gt;l&lt;/u&gt;') . '</p>'
    );
    $check('non-http link stays text', '[x](javascript:alert(1))', '<p>[x](javascript:alert(1))</p>');
    $check('paragraphs and line breaks', "One\ntwo\n\n\nThree", "<p>One<br />\ntwo</p><p>Three</p>");
    $check('empty', "  \n\n ", '');
    $check('only a bare citation', '(https://example.com/x)', '');

    if ($failures) {
        fwrite(STDERR, "$failures failure(s)\n");
        exit(1);
    }
    echo "SummaryHtmlTest: ok\n";
}
