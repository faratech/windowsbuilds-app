<?php
/** Standalone controller test with a fake HTTP client and a monotonic clock. */
declare(strict_types=1);

namespace XF\Pub\Controller {
    class AbstractController {
        protected function error(string $message, int $code): \RuntimeException {
            return new \RuntimeException($message, $code);
        }
        protected function exception(\RuntimeException $e): \RuntimeException { return $e; }
    }
}

namespace WindowsBuilds\Service {
    class ReleaseClassifier {
        public static function generation(): string { return 'fixture'; }
    }
}

namespace GuzzleHttp {
    interface ClientInterface {}
}

namespace Psr\Http\Message {
    interface ResponseInterface {}
}

namespace GuzzleHttp\Exception {
    class ConnectException extends \RuntimeException {
        public function getHandlerContext(): array { return ['errno' => $this->getCode()]; }
    }
}

namespace WindowsBuilds\Pub\Controller {
    function hrtime(bool $numeric): int { return \FixtureClient::$now; }
    function usleep(int $microseconds): void {
        if ($microseconds <= 0) {
            throw new \LogicException('Retry did not back off');
        }
        \FixtureClient::$now += $microseconds * 1000;
    }
}

namespace {
    use GuzzleHttp\Exception\ConnectException;
    use WindowsBuilds\Pub\Controller\Builds;

    require __DIR__ . '/../xenforo-addon/Pub/Controller/Builds.php';

    final class XF {
        public static int $errors = 0;
        public static function logError(string $message): void {
            if (str_contains($message, 'deadline') || str_contains($message, 'back off')) {
                throw new LogicException($message);
            }
            self::$errors++;
        }
        public static function app() { throw new LogicException('Detail requests must bypass the add-on cache'); }
    }

    final class FixtureClient implements GuzzleHttp\ClientInterface, Psr\Http\Message\ResponseInterface {
        public static int $now = 0;
        public int $calls = 0;
        public int $readyAt = 0;
        public int $errno = 7;
        public int $status = 200;
        public string $body = '{"build":"12345.1234"}';
        public int $elapsedPerFailure = 0;
        public function get(string $url, array $options): self {
            if (++$this->calls > 12 || self::$now + (int)round($options['timeout'] * 1e9) > 8000000000
                || $options['timeout'] <= 0 || $options['connect_timeout'] > min(2, $options['timeout'])) {
                throw new LogicException('Request exceeds the shared deadline');
            }
            if (self::$now < $this->readyAt) {
                self::$now += min($this->elapsedPerFailure, (int)round($options['connect_timeout'] * 1e9));
                throw new ConnectException('offline', $this->errno);
            }
            return $this;
        }
        public function getStatusCode(): int { return $this->status; }
        public function getBody(): string { return $this->body; }
    }

    final class Page extends Builds {
        public function detail(): ?array { return $this->fetchDetailApi('/build/windows10/12345.1234'); }
    }

    function check(bool $result, string $message): void {
        if (!$result) {
            throw new RuntimeException($message);
        }
    }

    function fetch(FixtureClient $client): ?array {
        FixtureClient::$now = 0;
        XF::$errors = 0;
        (new ReflectionProperty(Builds::class, 'detailHttpClient'))->setValue(null, $client);
        return (new Page())->detail();
    }

    function unavailable(FixtureClient $client): void {
        try {
            fetch($client);
        } catch (RuntimeException $e) {
            check($e->getCode() === 503 && XF::$errors === 1, 'Expected one final 503');
            return;
        }
        throw new RuntimeException('Failed API was presented as available');
    }

    foreach ([0, 150000000, 6350000000] as $readyAt) {
        $client = new FixtureClient();
        $client->readyAt = $readyAt;
        check(fetch($client) === ['build' => '12345.1234'], 'Did not recover the detail');
        check(XF::$errors === 0 && ($readyAt ? $client->calls > 1 : $client->calls === 1), 'Wrong retry count');
    }

    $client = new FixtureClient();
    $client->readyAt = 20000000000;
    unavailable($client);
    check($client->calls <= 12 && FixtureClient::$now < 8000000000, 'Unbounded retries');

    $client = new FixtureClient();
    $client->elapsedPerFailure = 1990000000;
    $client->readyAt = 20000000000;
    unavailable($client);
    check($client->calls <= 4 && FixtureClient::$now <= 8000000000, 'Failure time was ignored');

    $client = new FixtureClient();
    $client->readyAt = 9000000000;
    $client->errno = 28;
    unavailable($client);
    check($client->calls === 1, 'Transport timeouts must not be replayed');

    $client = new FixtureClient();
    $client->status = 404;
    check(fetch($client) === null && $client->calls === 1 && XF::$errors === 0, '404 handling changed');

    foreach ([503, 429, 200] as $status) {
        $client = new FixtureClient();
        $client->status = $status;
        $client->body = 'invalid';
        unavailable($client);
        check($client->calls === 1, 'HTTP responses and invalid JSON must not be replayed');
    }
    echo "10 detail API checks passed\n";
}
