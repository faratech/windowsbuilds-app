<?php
/** Standalone SQL and presentation regression test. No XenForo or external service. */
declare(strict_types=1);

namespace WindowsBuilds\Pub\Controller {
    class Builds {
        public static function tagForBase(string $family, string $build): ?string { return null; }
    }
}

namespace {
    use WindowsBuilds\Widget\ThreadUpdateCard;

    final class XF {
        public static PDO $fixture;
        public static function db(): self { return new self(); }
        public function fetchAll(string $sql, array $params): array {
            $query = self::$fixture->prepare($sql);
            $query->execute($params);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        }
        public function fetchAllColumn(string $sql, array $params): array {
            return array_column($this->fetchAll($sql, $params), 'value');
        }
    }

    require dirname(__DIR__) . '/xenforo-addon/Widget/ThreadUpdateCard.php';
    $db = XF::$fixture = method_exists(PDO::class, 'connect')
        ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $createFunction = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $db->$createFunction('DATEDIFF', static fn($a, $b) => 0);
    $db->$createFunction('FROM_UNIXTIME', static fn($ts) => $ts);
    $db->exec("
        CREATE TABLE xf_thread(thread_id INTEGER, post_date INTEGER);
        CREATE TABLE xf_post(post_id INTEGER, thread_id INTEGER, message_state TEXT);
        CREATE TABLE wf_content_build_ref(thread_id INTEGER, post_id INTEGER, kind TEXT,
          value TEXT, family TEXT, build TEXT, origin TEXT, renderable INTEGER,
          family_confident INTEGER, channel TEXT, build_kind TEXT, created INTEGER, tier TEXT, is_first INTEGER);
        CREATE TABLE wf_build_kb(family TEXT, build TEXT, kb TEXT, kb_url TEXT, kb_title TEXT,
          release_date TEXT, update_type TEXT, servicing TEXT, known_issues_json TEXT,
          none_known INTEGER, fetched_at INTEGER);
        CREATE TABLE wf_kb_link_state(kb TEXT, state TEXT, checked_at INTEGER, final_url TEXT);
        INSERT INTO xf_thread VALUES (1, 123), (2, 124);
        INSERT INTO xf_post VALUES (11, 1, 'visible'), (22, 2, 'visible');
        INSERT INTO wf_content_build_ref VALUES
          (1, 11, 'kb', 'KB1234567', NULL, NULL, 'title', 0, 1, NULL, NULL, NULL, 'exact', 1),
          (2, 22, 'build', '26100.1234', 'windows11', '26100.1234', 'title', 1, 1, NULL, NULL, NULL, 'exact', 1);
        INSERT INTO wf_build_kb (family, build, kb, kb_url, kb_title)
          VALUES ('windows11', '26100.1234', 'KB1234567', 'https://support.microsoft.com/kb/example', 'Test KB');
    ");
    $method = new ReflectionMethod(ThreadUpdateCard::class, 'build');
    $archive = 'https://web.archive.org/web/20260806000728/https://support.microsoft.com/help/1234567';
    $catalog = 'https://www.catalog.update.microsoft.com/Search.aspx?q=KB1234567';
    $cases = 0;
    foreach ([1, 2] as $thread) {
        $original = $thread === 1 ? 'https://support.microsoft.com/help/1234567'
                                  : 'https://support.microsoft.com/kb/example';
        foreach ([
            [null, 0, null, $original],
            ['ok', 0, null, $original],
            ['blocked', 0, null, $original],
            ['dead', 1, null, null],
            ['dead', 61, null, $original],
            ['catalog', 1, null, $catalog],
            ['archive', 1, $archive, $archive],
            ['archive', 1, 'missing', null],
        ] as [$state, $age, $alternate, $expected]) {
            $db->exec('DELETE FROM wf_kb_link_state');
            if ($state !== null) {
                $db->prepare('INSERT INTO wf_kb_link_state VALUES (?, ?, ?, ?)')
                    ->execute(['KB1234567', $state, time() - $age * 86400, $alternate]);
            }
            $primary = $method->invoke(null, $thread)['primary'];
            if ($primary['kb'] !== 'KB1234567' || $primary['kb_url'] !== $expected) {
                throw new RuntimeException("Wrong KB destination for thread $thread and state $state ($age days)");
            }
            $expectedBuild = $thread === 2 ? '/builds/windows11/26100.1234/' : null;
            if ($primary['permalink'] !== $expectedBuild) {
                throw new RuntimeException('KB state changed the primary build permalink');
            }
            $cases++;
        }
    }
    echo "$cases KB destination checks passed\n";
}
