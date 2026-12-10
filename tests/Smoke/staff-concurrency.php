<?php

// This script and its workers only execute against the isolated PostgreSQL CI service.
use App\Models\OrganizationMembership;
use App\Models\OrganizationProfile;
use App\Models\School;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Staff\InvitationLinks;
use App\Staff\PortalAccess;
use App\Staff\Scope;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

function requireFixture(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

requireFixture(getenv('APP_ENV') === 'testing' && getenv('DB_CONNECTION') === 'pgsql'
    && getenv('DB_HOST') === 'p1-postgres' && getenv('DB_DATABASE') === 'empk_p1_fixture'
    && getenv('DB_USERNAME') === 'empk_fixture' && trim((string) getenv('DB_URL')) === '', 'Disposable fixture required.');

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
config(['staff.bff_key' => str_repeat('fixture', 6), 'staff.origin' => 'https://portal.example.test']);

$mode = $argv[1] ?? '';
if (in_array($mode, ['save', 'accept'], true)) {
    $payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    DB::statement("SET application_name = 'empk-p1-race-worker'");
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => config('staff.origin'),
        'HTTP_X_STAFF_BFF_KEY' => config('staff.bff_key'),
    ];
    if ($mode === 'save') {
        $request = Request::create('/api/staff/scopes/school/'.$payload['school_id'].'/draft', 'PATCH', [], [], [], $headers + [
            'HTTP_X_STAFF_CSRF' => $payload['session']['csrf'],
            'HTTP_AUTHORIZATION' => 'Bearer '.$payload['session']['token'],
            'HTTP_IF_MATCH' => '"1"',
        ], json_encode(['about' => ['description' => $payload['description']]], JSON_THROW_ON_ERROR));
    } else {
        $request = Request::create('/api/staff/invitations/accept', 'POST', [], [], [], $headers + [
            'HTTP_X_STAFF_CSRF' => app(PortalAccess::class)->guestCsrf(),
        ], json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    echo $response->getStatusCode(), PHP_EOL;
    exit;
}

requireFixture(! Schema::hasTable('migrations'), 'The PostgreSQL test database must be empty.');
requireFixture(Artisan::call('migrate', ['--force' => true]) === 0, 'Fixture migrations failed.');
requireFixture((bool) DB::scalar('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()'), 'Fixture TLS expected.');
$school = School::create(['nama' => 'Synthetic race fixture', 'slug' => 'race-fixture', 'jenjang' => 'SMA']);
$supervisor = User::factory()->create(['role' => 'super_admin', 'panel_activated_at' => now()]);
$editors = User::factory()->count(2)->create();
$profile = OrganizationProfile::create([
    'school_id' => $school->id, 'version' => 1, 'draft' => ['about' => ['description' => 'Original']],
    'updated_by' => $editors[0]->id,
]);
$workers = [];
foreach ($editors as $editor) {
    OrganizationMembership::create([
        'school_id' => $school->id, 'user_id' => $editor->id, 'role' => 'school_admin',
        'activated_at' => now(), 'granted_by' => $supervisor->id,
    ]);
    $worker = new Process([PHP_BINARY, __FILE__, 'save'], timeout: 25);
    $worker->setInput(json_encode([
        'school_id' => $school->id, 'description' => 'Synthetic editor '.$editor->id,
        'session' => app(PortalAccess::class)->issue($editor),
    ], JSON_THROW_ON_ERROR));
    $workers[] = $worker;
}

function race(array $workers, Closure $lock): array
{
    DB::transaction(function () use ($workers, $lock) {
        $lock();
        foreach ($workers as $worker) {
            $worker->start();
        }

        $deadline = microtime(true) + 12;
        do {
            DB::statement('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::table('pg_stat_activity')->where('application_name', 'empk-p1-race-worker')
                ->where('wait_event_type', 'Lock')->count();
            if ($waiting === 2) {
                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Both workers must reach the database lock before the race is released.');
    });

    $codes = [];
    foreach ($workers as $worker) {
        requireFixture($worker->wait() === 0, 'A PHP request worker failed.');
        $codes[] = (int) trim($worker->getOutput());
    }
    sort($codes);

    return $codes;
}

requireFixture(race($workers, fn () => OrganizationProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail()) === [200, 412],
    'Expected exactly one successful save and one stale writer.');
requireFixture($profile->refresh()->version === 2, 'The persisted version must advance only once.');
echo 'PostgreSQL 17 TLS: two concurrent HTTP saves, one 200, one 412, and one version increment.', PHP_EOL;

$email = 'manual-race@example.test';
[$invite, $link] = app(InvitationLinks::class)->create($supervisor, new Scope('school', $school->id), ['email' => $email, 'name' => 'Synthetic recipient'], 'manual-race-rehearsal');
$pass = bin2hex(random_bytes(24));
$payload = json_encode(['token' => substr($link, -64), 'password' => $pass, 'password_confirmation' => $pass], JSON_THROW_ON_ERROR);
$workers = [];
for ($i = 0; $i < 2; $i++) {
    $worker = new Process([PHP_BINARY, __FILE__, 'accept'], timeout: 25);
    $worker->setInput($payload);
    $workers[] = $worker;
}

requireFixture(race($workers, fn () => StaffInvitation::whereKey($invite->id)->lockForUpdate()->firstOrFail()) === [201, 404],
    'Expected exactly one successful activation and one used-link rejection.');
$user = User::where('email', $email)->sole();
requireFixture(OrganizationMembership::where('user_id', $user->id)->count() === 1, 'One assignment must exist.');
requireFixture($invite->refresh()->consumed_at !== null && $invite->token_digest === null, 'The link must be consumed.');
echo 'PostgreSQL 17 TLS: two concurrent activations, one 201, one 404, one account and one assignment.', PHP_EOL;
