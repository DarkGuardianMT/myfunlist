<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';
}

namespace MyFunList\Infrastructure {
    // Alleen dit testproces vervangt opslag; elke SQL-opdracht buiten de limiter wordt geweigerd.
    final class CounterConnection extends \PDO
    {
        public array $rows = [];
        public int $queries = 0;
        public int $admissions = 0;
        public bool $unavailable = false;
        private ?array $transaction = null;

        public function __construct()
        {
        }

        public function exec(string $statement): int|false
        {
            if ($statement !== 'SET SESSION innodb_lock_wait_timeout = 1, lock_wait_timeout = 1') {
                throw new \RuntimeException('Unexpected admission setup.');
            }
            return 0;
        }

        public function beginTransaction(): bool
        {
            $this->admissions++;
            $this->transaction = $this->rows;
            return true;
        }
        public function inTransaction(): bool { return $this->transaction !== null; }
        public function commit(): bool { $this->transaction = null; return true; }
        public function rollBack(): bool { $this->rows = $this->transaction; return $this->commit(); }

        public function prepare(string $query, array $options = []): \PDOStatement|false
        {
            $this->queries++;
            if ($this->unavailable) throw new \PDOException('fixture-secret storage failure');
            $sql = preg_replace('/\s+/', ' ', trim($query));
            if (!str_starts_with($sql, 'INSERT INTO rate_limit_counters ')
                && !str_starts_with($sql, 'SELECT request_count FROM rate_limit_counters ')
                && !str_starts_with($sql, 'UPDATE rate_limit_counters SET request_count = request_count + 1 ')
                && !str_starts_with($sql, 'DELETE FROM rate_limit_counters ')) {
                throw new \RuntimeException('Unexpected application SQL in public detail lookup.');
            }
            return new CounterStatement($this, $sql);
        }
    }

    final class CounterStatement extends \PDOStatement
    {
        private mixed $result = false;

        public function __construct(private readonly CounterConnection $connection, private readonly string $sql)
        {
        }

        public function execute(?array $params = null): bool
        {
            if (str_starts_with($this->sql, 'DELETE')) {
                $deleted = 0;
                foreach ($this->connection->rows as $key => $row) {
                    if ($row['expires'] <= $params[0] && $deleted < 100) {
                        unset($this->connection->rows[$key]);
                        $deleted++;
                    }
                }
                return true;
            }
            $key = implode(':', array_slice($params, 0, 3));
            if (str_starts_with($this->sql, 'INSERT')) {
                if ($this->connection->inTransaction()) {
                    $this->connection->rows[$key] ??= ['count' => 0, 'expires' => $params[3]];
                    return true;
                }
                $this->connection->rows[$key] = [
                    'count' => ($this->connection->rows[$key]['count'] ?? 0) + 1, 'expires' => $params[3],
                ];
            } elseif (str_starts_with($this->sql, 'UPDATE') && $this->connection->inTransaction()) {
                $this->connection->rows[$key]['count']++;
            } else {
                $this->result = $this->connection->rows[$key]['count'] ?? false;
            }
            return true;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            return $this->result;
        }
    }

    final class Database
    {
        public static ?CounterConnection $connection = null;

        public function connect(int $timeoutSeconds = 0): \PDO
        {
            return self::$connection ??= new CounterConnection();
        }
    }
}

namespace MyFunList\RateLimit {
    final class FixtureClock
    {
        public static int $now = 1800000020;
    }

    function time(): int
    {
        return FixtureClock::$now;
    }
}

namespace MyFunList\Provider {
    // De echte bootstrap en normalisatie draaien, maar er gaat geen verzoek naar een provider.
    final class CurlProviderHttpClient implements ProviderHttpClient, IgdbTransport
    {
        public static int $calls = 0;

        public function __construct(private readonly ?ProviderAdmission $admission = null)
        {
        }

        public function twitchToken(string $clientId, string $secret, int $deadlineNs): array
        {
            $this->admission->admit('id.twitch.tv');
            self::$calls++;
            return ['access_token' => 'fixture', 'expires_in' => 3600, 'token_type' => 'bearer'];
        }

        public function igdbGames(string $clientId, string $token, string $query, int $deadlineNs): array
        {
            if (session_status() !== PHP_SESSION_NONE) throw new \RuntimeException('Session held during IGDB request.');
            $this->admission->admit('api.igdb.com');
            self::$calls++;
            return [['id' => 42, 'name' => 'Synthetic game']];
        }

        public function get(string $url, array $headers = []): array
        {
            $path = parse_url($url, PHP_URL_PATH);
            if ($path === '/3/movie/now_playing') {
                if ($this->admission === null || session_status() !== PHP_SESSION_NONE) {
                    throw new \RuntimeException('Cinema refresh must have admission and a closed session.');
                }
                $this->admission->admit('api.themoviedb.org');
                self::$calls++;
                return ['results' => [['id' => 42, 'title' => 'Fixture movie']]];
            }
            self::$calls++;
            $id = substr($path, strrpos($path, '/') + 1);
            if (str_contains($path, '/volumes/')) return ['id' => $id, 'volumeInfo' => ['title' => 'Book']];
            return ['id' => $id, 'title' => 'Movie', 'name' => 'Show or game'];
        }
    }
}

namespace {
    use MyFunList\Http\JsonResponse;
    use MyFunList\Infrastructure\Database;
    use MyFunList\Infrastructure\PhpSession;
    use MyFunList\Provider\CurlProviderHttpClient;
    use MyFunList\Provider\ProviderAdmission;
    use MyFunList\RateLimit\FixtureClock;
    use MyFunList\RateLimit\RateLimiter;

    require __DIR__ . '/support/session_users.php';

    $checks = 0;
    function verifyMediaLimit(bool $condition, string $message): void
    {
        global $checks;
        $checks++;
        if (!$condition) throw new RuntimeException($message);
    }

    $originalEnvironment = $_ENV;
    $originalServer = $_SERVER;
    $originalCookies = $_COOKIE;
    try {
        $_ENV['APP_ENV'] = 'testing';
        $_ENV['DB_PORT'] = 'invalid';
        $_ENV['RATE_LIMIT_SECRET'] = 'fixture-secret-at-least-thirty-two-characters';
        $_ENV['TMDB_API_TOKEN'] = $_ENV['RAWG_API_KEY'] = $_ENV['GOOGLE_BOOKS_API_KEY'] = 'fixture-secret';
        unset($_SERVER['HTTP_COOKIE'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_CSRF_TOKEN']);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.80';
        $app = require dirname(__DIR__) . '/config/bootstrap.php';
        $connection = Database::$connection;
        verifyMediaLimit($connection === null && session_status() === PHP_SESSION_NONE,
            'Bootstrapping public routes must not connect to storage or open a session.');
        $policies = require dirname(__DIR__) . '/config/rate_limits.php';
        verifyMediaLimit($policies['media_detail_ip'] === ['limit' => 30, 'window' => 60]
            && $policies['discover_ip'] === ['limit' => 60, 'window' => 60],
            'Detail and Discover limits must remain distinct documented policies.');
        $paths = ['/api/v1/media/book/google-books/Ab_9-x', '/api/v1/media/movie/tmdb/42',
            '/api/v1/media/tv/tmdb/42', '/api/v1/media/game/rawg/62'];
        $headers = new ReflectionProperty(JsonResponse::class, 'headers');
        for ($request = 0; $request < 30; $request++) {
            $response = $app->handle('GET', $paths[$request % 4]);
            verifyMediaLimit($response->status === 200 && $headers->getValue($response)['Cache-Control'] === 'no-store',
                'Ordinary anonymous browsing must reach all real detail routes without HTTP caching.');
        }
        verifyMediaLimit(CurlProviderHttpClient::$calls === 30 && session_status() === PHP_SESSION_NONE,
            'Successful detail requests must perform one provider call each and never start authentication.');
        foreach ($paths as $path) {
            $response = $app->handle('GET', $path);
            $responseHeaders = $headers->getValue($response);
            verifyMediaLimit($response->status === 429 && $responseHeaders['Retry-After'] === '40'
                && $responseHeaders['Cache-Control'] === 'no-store'
                && json_decode($response->body(), true)['error']['code'] === 'rate_limited',
                'All detail types must share the detail IP limit and return a deterministic Retry-After.');
        }
        verifyMediaLimit(CurlProviderHttpClient::$calls === 30, 'Blocked details must not contact providers.');
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
        verifyMediaLimit($app->handle('GET', $paths[0])->status === 429,
            'Forged proxy headers must not bypass the observed-IP detail limit.');

        $connection = Database::$connection;
        $queries = $connection->queries;
        foreach (['/api/v1/media/book/google-books/%2F', '/api/v1/media/movie/tmdb/0',
            '/api/v1/media/book/tmdb/42', '/api/v1/media/game/rawg/' . str_repeat('1', 21)] as $path) {
            verifyMediaLimit($app->handle('GET', $path)->status === 404 && $app->handle('POST', $path)->status === 404,
                'Invalid identities must stay 404 even when the detail IP is rate-limited.');
        }
        verifyMediaLimit($connection->queries === $queries && CurlProviderHttpClient::$calls === 30,
            'Invalid routes must not contact storage or providers.');
        verifyMediaLimit($app->handle('POST', $paths[0])->status === 405 && $connection->queries === $queries,
            'Unsupported methods must remain 405 without consuming the detail limit.');

        verifyMediaLimit($app->handle('GET', '/api/v1/discover/movie')->status === 422,
            'Exhausting detail limits must not exhaust the separate Discover policy.');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.81';
        verifyMediaLimit($app->handle('GET', $paths[1])->status === 200,
            'A different observed IP must have an independent detail budget.');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.80';
        FixtureClock::$now += 40;
        verifyMediaLimit($app->handle('GET', $paths[2])->status === 200,
            'A new fixed window must allow browsing again.');

        // Een tweede bootstrap gebruikt dezelfde opslag, zoals afzonderlijke PHP-workers dat doen.
        $otherApp = require dirname(__DIR__) . '/config/bootstrap.php';
        for ($request = 1; $request < 30; $request++) $otherApp->handle('GET', $paths[3]);
        verifyMediaLimit($app->handle('GET', $paths[0])->status === 429,
            'Separate application instances must share counters rather than local request state.');
        $calls = CurlProviderHttpClient::$calls;
        $connection->unavailable = true;
        $response = $app->handle('GET', $paths[0]);
        verifyMediaLimit($response->status === 503 && !str_contains($response->body(), 'fixture-secret')
            && json_decode($response->body(), true)['error']['code'] === 'service_unavailable'
            && CurlProviderHttpClient::$calls === $calls, 'Limiter storage failure must fail closed before provider access.');
        $connection->unavailable = false;
        $_ENV['APP_ENV'] = 'production';
        $_ENV['RATE_LIMIT_SECRET'] = '';
        $queries = $connection->queries;
        $response = $app->handle('GET', $paths[0]);
        verifyMediaLimit($response->status === 503 && $connection->queries === $queries
            && CurlProviderHttpClient::$calls === $calls && !str_contains($response->body(), 'RATE_LIMIT_SECRET'),
            'Missing production limiter configuration must fail safely before storage and provider access.');
        verifyMediaLimit(session_status() === PHP_SESSION_NONE, 'The endpoint must never start a session.');

        $fixture = sys_get_temp_dir() . '/myfunlist-cinema-route-' . bin2hex(random_bytes(8));
        verifyMediaLimit(mkdir($fixture, 0700) && mkdir($fixture . '/sessions', 0700) && mkdir($fixture . '/cache', 0700),
            'Could not create isolated cinema route fixtures.');
        try {
            $environmentDirectory = $fixture;
            $_ENV['APP_ENV'] = 'testing';
            $_ENV['RATE_LIMIT_SECRET'] = 'fixture-secret-at-least-thirty-two-characters';
            $_ENV['SESSION_SAVE_PATH'] = $fixture . '/sessions';
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            unset($_SERVER['HTTPS']);
            $_ENV['NL_CINEMA_CACHE_DIRECTORY'] = '';
            $disabled = require dirname(__DIR__) . '/config/bootstrap.php';
            $cinemaPath = '/api/v1/collections/nl-cinema';
            $response = $disabled->handle('GET', $cinemaPath);
            verifyMediaLimit($response->status === 404 && $response->errorCode() === 'not_found'
                && $connection->queries === $queries && CurlProviderHttpClient::$calls === $calls
                && session_status() === PHP_SESSION_NONE, 'The default-off route must stop before sessions, admission or provider I/O.');

            $cookieFor = static function (string $account): array {
                $_COOKIE = [];
                session_id('');
                $session = new PhpSession();
                $session->authenticate($account, 1);
                $cookie = [session_name() => session_id()];
                $session->close();
                return $cookie;
            };
            $limitedCookie = $cookieFor('10');
            $eligibleCookie = $cookieFor('20');

            $_ENV['NL_CINEMA_CACHE_DIRECTORY'] = $fixture . '/cache';
            $cinema = require dirname(__DIR__) . '/config/bootstrap.php';
            $admission = new ProviderAdmission(new RateLimiter(new Database(), $policies));
            FixtureClock::$now += 60;
            $_SERVER['REMOTE_ADDR'] = '203.0.113.82';
            for ($start = 0; $start < 3; $start++) {
                $admission->forAccount('10', static fn () => $admission->admit('api.themoviedb.org'));
            }

            // Het account blijft begrensd vanaf een ander netwerk. Een andere aanvrager kan wel vernieuwen.
            $_SERVER['REMOTE_ADDR'] = '203.0.113.83';
            session_id($limitedCookie['myfunlist_session']);
            $_COOKIE = $limitedCookie;
            $response = $cinema->handle('GET', $cinemaPath);
            verifyMediaLimit($response->status === 503 && $response->errorCode() === 'collection_unavailable'
                && $headers->getValue($response)['Retry-After'] === '10' && CurlProviderHttpClient::$calls === $calls
                && session_status() === PHP_SESSION_NONE, 'The real route must admit under the signed-in account after closing the session.');

            for ($attempt = 1; $attempt < 6; $attempt++) $cinema->handle('GET', $cinemaPath);
            $admissions = $connection->admissions;
            $response = $cinema->handle('GET', $cinemaPath);
            verifyMediaLimit($response->status === 503 && $headers->getValue($response)['Retry-After'] === '60'
                && $connection->admissions === $admissions && CurlProviderHttpClient::$calls === $calls,
                'Repeated refreshes from one IP must stop before reaching provider admission.');

            $_SERVER['REMOTE_ADDR'] = '203.0.113.84';
            session_id($eligibleCookie['myfunlist_session']);
            $_COOKIE = $eligibleCookie;
            $response = $cinema->handle('GET', $cinemaPath);
            verifyMediaLimit($response->status === 200 && json_decode($response->body(), true)['data']['items'][0]['sourceId'] === '42'
                && CurlProviderHttpClient::$calls === $calls + 1 && session_status() === PHP_SESSION_NONE,
                'An eligible account must refresh immediately after a requester-specific denial.');

            $reads = $connection->queries;
            $_COOKIE = [];
            verifyMediaLimit($cinema->handle('GET', $cinemaPath)->body() === $response->body()
                && CurlProviderHttpClient::$calls === $calls + 1 && $connection->queries === $reads && session_status() === PHP_SESSION_NONE,
                'A guest warm read must reuse the public snapshot without session or provider admission.');

            $cache = $fixture . '/cache/tmdb-now-playing-nl-en-us-1-v1';
            verifyMediaLimit(unlink($cache), 'Could not reset the synthetic collection fixture.');
            FixtureClock::$now += 60;
            foreach (['203.0.113.85', '203.0.113.86', '203.0.113.87'] as $address) {
                $_SERVER['REMOTE_ADDR'] = $address;
                $admission->forAccount(null, static fn () => $admission->admit('api.themoviedb.org'));
            }
            $_SERVER['REMOTE_ADDR'] = '203.0.113.88';
            $response = $cinema->handle('GET', $cinemaPath);
            verifyMediaLimit($response->status === 503 && $headers->getValue($response)['Retry-After'] === '10'
                && CurlProviderHttpClient::$calls === $calls + 1, 'A guest-only shared allowance must still deny a guest refresh.');
            session_id($eligibleCookie['myfunlist_session']);
            $_COOKIE = $eligibleCookie;
            verifyMediaLimit($cinema->handle('GET', $cinemaPath)->status === 200 && CurlProviderHttpClient::$calls === $calls + 2,
                'A guest-only shared allowance must leave immediate refresh available to an eligible member.');

            verifyMediaLimit(unlink($cache), 'Could not reset the synthetic collection fixture.');
            FixtureClock::$now += 60;
            for ($attempt = 0; $attempt < 6; $attempt++) {
                $_SERVER['REMOTE_ADDR'] = '192.0.2.' . ($attempt + 1);
                $admission->forAccount((string) ($attempt + 1), static fn () => $admission->admit('api.themoviedb.org'));
            }
            $_SERVER['REMOTE_ADDR'] = '192.0.2.100';
            $response = $cinema->handle('GET', $cinemaPath);
            $admissions = $connection->admissions;
            verifyMediaLimit($response->status === 503 && $headers->getValue($response)['Retry-After'] === '900'
                && CurlProviderHttpClient::$calls === $calls + 2, 'The provider-wide budget must still set a shared collection cooldown.');
            $_SERVER['REMOTE_ADDR'] = '192.0.2.101';
            verifyMediaLimit($cinema->handle('GET', $cinemaPath)->status === 503 && $connection->admissions === $admissions,
                'The provider-wide cooldown must prevent repeated admission attempts from other IPs.');

            $_ENV['IGDB_ENABLED'] = 'false';
            $_ENV['IGDB_TESTER_USER_IDS'] = '20';
            $_ENV['IGDB_STATE_DIRECTORY'] = $fixture . '/cache';
            $_ENV['IGDB_CLIENT_ID'] = 'fixture';
            $_ENV['IGDB_CLIENT_SECRET'] = 'fixture-only';
            $_COOKIE = [];
            $calls = CurlProviderHttpClient::$calls;
            $_GET = ['q' => 'Synthetic', 'provider' => 'igdb'];
            $search = '/api/v1/discover/game';
            $detail = '/api/v1/media/game/igdb/42';
            verifyMediaLimit($app->handle('GET', $search)->status === 404 && $app->handle('GET', $detail)->status === 404
                && $app->handle('GET', '/api/v1/discover/movie')->status === 422
                && CurlProviderHttpClient::$calls === $calls, 'Disabled IGDB routes must not dispatch.');
            $_ENV['IGDB_ENABLED'] = 'true';
            verifyMediaLimit($app->handle('GET', $search)->status === 404, 'Anonymous searches must remain closed.');
            session_id($eligibleCookie['myfunlist_session']);
            $_COOKIE = $eligibleCookie;
            $response = $app->handle('GET', $search);
            verifyMediaLimit($response->status === 200 && json_decode($response->body(), true)['data'][0]['source'] === 'igdb'
                && $app->handle('GET', $detail)->status === 200 && CurlProviderHttpClient::$calls === $calls + 3,
                'Signed-in IGDB routes should share one token, with one admitted games call per read.');
            $admission->forAccount('20', static fn () => $admission->admit('api.igdb.com'));
            $_SERVER['REMOTE_ADDR'] = '203.0.113.102';
            verifyMediaLimit($app->handle('GET', $search)->status === 429 && CurlProviderHttpClient::$calls === $calls + 3,
                'Account limits must survive network changes and apply before outbound IGDB work.');
            $admission->forAccount('20', static fn () => $admission->admit('api.rawg.io'));
            foreach (['21', '22', '23'] as $account) {
                $_SERVER['REMOTE_ADDR'] = '203.0.113.' . $account;
                try {
                    $admission->forAccount($account, static fn () => $admission->admit('id.twitch.tv'));
                    verifyMediaLimit($account !== '23', 'Fourth Twitch renewal unexpectedly admitted.');
                } catch (\MyFunList\RateLimit\RateLimitExceeded $error) {
                    verifyMediaLimit($account === '23' && $error->shared, 'Twitch needs its own shared renewal budget.');
                }
            }
        } finally {
            (new PhpSession())->close();
            foreach ([$fixture . '/sessions', $fixture . '/cache'] as $directory) {
                foreach (glob($directory . '/*') as $file) unlink($file);
                rmdir($directory);
            }
            rmdir($fixture);
        }

        echo 'Media rate-limit pipeline checks passed (', $checks,
            " assertions; only counter SQL accepted by storage double, no database/network I/O).\n";
    } finally {
        $_ENV = $originalEnvironment;
        $_SERVER = $originalServer;
        $_COOKIE = $originalCookies;
    }
}
