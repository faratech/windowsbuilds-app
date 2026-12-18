<?php
/**
 * windowsforum#1411: the "Update details" card must not list CVEs whose only reference is a post
 * that is deleted, moderated, or now in another thread. build() already joins xf_post for its KB and
 * build rows; cves() must apply the same join, or a stale CVE ref alone keeps a card open.
 * Standalone: in-memory SQLite, no XenForo or external service.
 * Run: php -n tests/ThreadUpdateCardCveVisibilityTest.php; echo $?
 */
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
        INSERT INTO xf_thread VALUES (1, 100), (2, 200), (3, 300);
        -- thread 1: one visible post, one soft-deleted, one moderated; post 14 was moved to thread 3,
        -- post 15 no longer exists
        INSERT INTO xf_post VALUES (11, 1, 'visible'), (12, 1, 'deleted'), (13, 1, 'moderated'), (14, 3, 'visible');
        -- thread 2: its only post naming a CVE was deleted
        INSERT INTO xf_post VALUES (21, 2, 'visible'), (22, 2, 'deleted');
        INSERT INTO wf_content_build_ref (thread_id, post_id, kind, value, tier, is_first) VALUES
          (1, 11, 'cve', 'CVE-2026-0001', 'exact', 0),
          (1, 12, 'cve', 'CVE-2026-0002', 'exact', 0),
          (1, 13, 'cve', 'CVE-2026-0003', 'exact', 0),
          (1, 14, 'cve', 'CVE-2026-0004', 'exact', 0),
          (1, 15, 'cve', 'CVE-2026-0005', 'exact', 0),
          (2, 22, 'cve', 'CVE-2026-0009', 'exact', 0);
    ");

    $fail = 0;
    $check = function (bool $ok, string $name) use (&$fail): void {
        echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
        if (!$ok) {
            $fail++;
        }
    };

    $build = new ReflectionMethod(ThreadUpdateCard::class, 'build');
    $cves = new ReflectionMethod(ThreadUpdateCard::class, 'cves');

    $ids = array_column($cves->invoke(null, 1)['items'], 'id');
    $check($ids === ['CVE-2026-0001'], 'cves() lists only CVEs named in a visible post still in the thread (got ' . json_encode($ids) . ')');

    $card = $build->invoke(null, 1);
    $cardIds = array_column($card['cves']['items'] ?? [], 'id');
    $check($cardIds === ['CVE-2026-0001'], 'the CVE-only card shows only the visible CVE');

    $check($build->invoke(null, 2) === null, 'a thread whose only CVE ref is in a deleted post renders no card');

    echo $fail ? "$fail failure(s)\n" : "all ok\n";
    exit($fail ? 1 : 0);
}
