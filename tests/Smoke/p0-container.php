<?php

declare(strict_types=1);

const ORIGIN = 'http://127.0.0.1:8080';
const DB_FILE = '/tmp/empk-p0-smoke.sqlite';
const STALE_VALIDATORS = [
    'If-None-Match: *',
    'If-Modified-Since: Fri, 01 Jan 2038 00:00:00 GMT',
];

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function request(string $path, string $method = 'GET', array $headers = ['Accept: application/json']): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => $headers,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 3,
    ]]);
    $body = @file_get_contents(ORIGIN.$path, context: $context);
    $lines = $http_response_header ?? [];
    if ($body === false || ! preg_match('/^HTTP\/1\.[01] (\d{3})\b/', $lines[0] ?? '', $match)) {
        throw new RuntimeException("No valid HTTP response for $method $path.");
    }

    $received = [];
    foreach (array_slice($lines, 1) as $line) {
        [$name, $value] = explode(':', $line, 2);
        $received[strtolower($name)][] = trim($value);
    }

    return [(int) $match[1], $received, $body];
}

check(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3, 'Smoke requires PHP 8.3.');
check(getenv('APP_ENV') === 'testing' && getenv('DB_CONNECTION') === 'sqlite'
    && getenv('DB_DATABASE') === DB_FILE && getenv('DB_URL') === ''
    && getenv('RAILWAY_ENVIRONMENT_ID') === false && ! file_exists(DB_FILE),
    'Expected an isolated, unused SQLite fixture.');

$fixture = new PDO('sqlite:'.DB_FILE);
$fixture->exec(<<<'SQL'
    CREATE TABLE schools (
        id INTEGER PRIMARY KEY, slug TEXT, nama TEXT, is_published INTEGER,
        status_verifikasi TEXT, verified_at TEXT, verified_by INTEGER
    );
    INSERT INTO schools VALUES (1, 'legacy-school', 'Synthetic School', 1, 'draft', NULL, NULL);
    CREATE TABLE foundations (id INTEGER PRIMARY KEY, slug TEXT, is_active INTEGER);
    INSERT INTO foundations VALUES (1, 'legacy-lpk', 1);
    CREATE TABLE news_posts (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, status TEXT, published_at TEXT);
    INSERT INTO news_posts VALUES (1, 'fixture-news', 'Synthetic News', 'published', '2024-01-01 00:00:00');
    SQL);

for ($attempt = 1; ; $attempt++) {
    try {
        [$status] = request('/up');
        check($status === 200, 'Container /up is unhealthy.');
        break;
    } catch (RuntimeException $error) {
        if ($attempt === 20) {
            throw $error;
        }
        usleep(250_000);
    }
}

$directoryChecks = 0;
$directory = [
    '/api/schools' => 200,
    '/api/foundations' => 200,
    '/api/schools/legacy-school' => 404,
    '/api/foundations/legacy-lpk' => 404,
    '/api/schools/unknown' => 404,
    '/api/foundations/unknown' => 404,
];
foreach ($directory as $path => $expected) {
    foreach ([['GET', $path, []], ['GET', $path.'?cachebust=1', STALE_VALIDATORS], ['HEAD', $path, STALE_VALIDATORS]] as [$method, $url, $validators]) {
        [$status, $headers, $body] = request($url, $method, ['Accept: application/json', ...$validators]);
        check($status === $expected, "$method $url must return $expected, got $status.");
        check(in_array('no-store', array_map('trim', explode(',', implode(',', $headers['cache-control'] ?? []))), true),
            "$method $url must be no-store.");
        check(! isset($headers['set-cookie']), "$method $url must not initialize a session.");
        if ($expected === 200) {
            check(($headers['x-empk-publication'] ?? []) === ['strict-v1'], "$method $url must carry the P0 publication marker.");
        }
        if ($method === 'HEAD') {
            check($body === '', "HEAD $url must have no body.");
        } elseif ($expected === 200) {
            check($body === '[]', "$url must return an empty JSON list.");
        } else {
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            check(is_array($decoded) && isset($decoded['message']) && ! isset($decoded['data']) && ! isset($decoded['slug'])
                && ! str_contains($body, 'Synthetic School'), "$url must not expose a profile.");
        }
        $directoryChecks++;
    }
}

$routes = [
    ['/healthz', 'ok'],
    ['/admin/login', 'wire:submit="authenticate"'],
    ['/admin/activate', 'name="activation_code"'],
    ['/api/berita', '"slug":"fixture-news"'],
    ['/api/berita/fixture-news', '"slug":"fixture-news"'],
    ['/favicon.ico', null],
];
foreach ($routes as [$path, $marker]) {
    [$status, , $body] = request($path);
    check($status === 200, "$path must stay available, got $status.");
    check($marker === null || str_contains($body, $marker), "$path returned the wrong content.");
}

[$status, $headers] = request('/admin', headers: ['Accept: text/html']);
check($status === 302 && str_ends_with($headers['location'][0] ?? '', '/admin/login'), 'A guest browser must be redirected to Filament login.');
[$status] = request('/admin');
check($status === 401, 'An unauthenticated JSON request to Filament must return 401.');

printf("PASS: %d P0 directory responses and %d unaffected route checks.\n", $directoryChecks, count($routes) + 3);
