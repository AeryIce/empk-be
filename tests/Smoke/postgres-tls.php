<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$mode = $argv[1] ?? '';
$host = match ($mode) {
    'require-tls', 'reject-db-url' => 'empk-fixture-tls',
    'prefer-control', 'require-reject' => 'empk-fixture-plain',
    default => null,
};

check($host !== null && getenv('APP_ENV') === 'testing' && getenv('RAILWAY_ENVIRONMENT_ID') === false
    && getenv('DB_CONNECTION') === 'pgsql' && getenv('DB_HOST') === $host
    && getenv('DB_PORT') === '5432' && getenv('DB_USERNAME') === 'empk_fixture'
    && getenv('DB_DATABASE') === 'empk_fixture', 'Expected disposable PostgreSQL fixture settings.');

$url = $mode === 'reject-db-url' ? 'pgsql://empk-fixture-tls/empk_fixture?sslmode=disable' : '';
check(getenv('DB_URL') === $url, 'Unexpected fixture URL.');

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

if ($mode === 'reject-db-url') {
    try {
        $app->make(Kernel::class)->bootstrap();
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'DB_URL is unsupported for PostgreSQL. Use the individual DB connection settings.',
            'Expected PostgreSQL DB_URL to be rejected by configuration.');
        echo "PASS reject-db-url: PostgreSQL bootstrap rejects the URL before opening a connection.\n";
        exit(0);
    }

    throw new RuntimeException('PostgreSQL bootstrap accepted a DB_URL override.');
}

$app->make(Kernel::class)->bootstrap();
$config = $app['config'];
check($config->get('database.connections.pgsql.sslmode') === 'require', 'Expected mandatory TLS in the image configuration.');

if ($mode === 'prefer-control') {
    // Apply the baseline mode in this disposable control process only.
    $config->set('database.connections.pgsql.sslmode', 'prefer');
}

$connection = $app->make('db')->connection();
$effectiveMode = $mode === 'prefer-control' ? 'prefer' : 'require';
check($connection->getConfig('sslmode') === $effectiveMode && $connection->getConfig('host') === $host,
    'Unexpected effective Laravel PDO connection settings.');

try {
    if ($mode === 'require-reject') {
        try {
            $connection->getPdo();
        } catch (PDOException $error) {
            check(str_contains($error->getMessage(), 'server does not support SSL, but SSL was required'),
                'The connection failed for a reason other than TLS refusal.');
            echo "PASS require-reject: Laravel PDO refused the reachable TLS-disabled PostgreSQL fixture.\n";
            return;
        }

        throw new RuntimeException('Laravel PDO connected without TLS despite require.');
    }

    $pdo = $connection->getPdo();
    $pdo->exec('BEGIN TRANSACTION READ ONLY');
    try {
        $row = $pdo->query(<<<'SQL'
            SELECT ssl, version, current_setting('transaction_read_only') AS read_only,
                current_setting('ssl') AS server_ssl,
                current_setting('server_version_num')::int AS server_version_num
            FROM pg_catalog.pg_stat_ssl
            WHERE pid = pg_backend_pid()
            SQL)->fetch(PDO::FETCH_ASSOC);
        check(is_array($row) && $row['read_only'] === 'on', 'Expected this PDO session to be read-only.');
        check(intdiv((int) $row['server_version_num'], 10000) === 17, 'Expected PostgreSQL 17.');
        $tls = $mode === 'require-tls';
        check($row['server_ssl'] === ($tls ? 'on' : 'off'), 'Unexpected PostgreSQL fixture SSL mode.');
        check($row['ssl'] === $tls, 'Unexpected negotiated TLS status.');
        check($tls ? preg_match('/^TLSv[0-9.]+$/D', (string) $row['version']) === 1 : $row['version'] === null,
            'Unexpected negotiated TLS protocol.');
    } finally {
        $pdo->exec('ROLLBACK');
    }

    printf("PASS %s: ssl=%s, protocol=%s, read_only=true, postgres_version_num=%d\n",
        $mode, $tls ? 'true' : 'false', $row['version'] ?? 'none', $row['server_version_num']);
} finally {
    $pdo = null;
    $connection->disconnect();
}
