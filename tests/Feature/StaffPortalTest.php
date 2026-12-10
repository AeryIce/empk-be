<?php

namespace Tests\Feature;

use App\Filament\Resources\StaffInvitationResource\Pages\ListStaffInvitations;
use App\Models\Foundation;
use App\Models\OrganizationMembership;
use App\Models\ProfileRevision;
use App\Models\School;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Staff\Invitations;
use App\Staff\Scope;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class StaffPortalTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/staff';

    private const ORIGIN = 'https://portal.example.test';

    private const PASSWORD = 'Synthetic passphrase 239!';

    protected function setUp(): void
    {
        parent::setUp();
        config(['staff.bff_key' => str_repeat('s', 40), 'staff.origin' => self::ORIGIN]);
    }

    public function test_bff_boundary_csrf_and_isolated_session(): void
    {
        $admin = $this->supervisor();
        $this->getJson(self::ROOT.'/me/scopes')->assertUnauthorized()->assertHeaderContains('Cache-Control', 'no-store');
        $this->actingAs($admin, 'web')->getJson(self::ROOT.'/me/scopes', $this->headers())->assertUnauthorized();
        $this->postJson(self::ROOT.'/session', $this->credentials($admin), $this->headers())->assertStatus(419);
        $headers = $this->guest();
        $this->postJson(self::ROOT.'/session', $this->credentials($admin), array_replace($headers, ['Origin' => 'https://other.test']))->assertStatus(419);
        $this->postJson(self::ROOT.'/session', $this->credentials($admin), $headers)->assertCreated()->assertHeaderContains('Cache-Control', 'no-store');
        $this->getJson(self::ROOT.'/unknown', $this->headers())->assertNotFound()->assertHeaderContains('Cache-Control', 'no-store');
    }

    public function test_expired_and_revoked_portal_sessions_are_denied(): void
    {
        $admin = $this->supervisor();
        $headers = $this->login($admin);
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertJsonPath('audience', 'supervisor');
        $this->deleteJson(self::ROOT.'/session', [], $headers)->assertNoContent();
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertUnauthorized();

        $headers = $this->login($admin);
        $this->travel(31)->minutes();
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertUnauthorized();
    }

    public function test_staff_and_panel_capabilities_stay_separate(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $staff = $this->user();
        $this->assign($staff, 'school', $school->id, $admin);
        $this->assertFalse($staff->canAccessPanel(Filament::getPanel('admin')));
        $headers = $this->login($staff);
        $this->getJson(self::ROOT.'/supervisor/summary', $headers)->assertForbidden();
        $this->postJson(self::ROOT.'/supervisor/invitations', [], $headers)->assertForbidden();
        $this->actingAs($staff, 'web')->get('/admin')->assertForbidden();

        foreach ([$admin, $this->supervisor('super_moderator')] as $reviewer) {
            $headers = $this->login($reviewer);
            $this->getJson(self::ROOT.'/supervisor/summary', $headers)->assertOk()->assertJsonPath('school.unreviewed', 1);
            $this->getJson(self::ROOT.'/supervisor/statuses?kind=school&status=unreviewed', $headers)->assertOk()->assertJsonPath('total', 1);
            $this->getJson(self::ROOT."/supervisor/scopes/school/{$school->id}/preview", $headers)->assertOk()->assertJsonPath('read_only', true);
            $this->patchJson(self::ROOT."/scopes/school/{$school->id}/draft", $this->draft(), $this->version($headers, 0))->assertForbidden();
        }
    }

    public function test_scope_idor_and_foundation_child_access_rules(): void
    {
        $foundation = $this->foundation();
        $one = $this->school('one', $foundation);
        $two = $this->school('two', $foundation);
        $admin = $this->supervisor();
        $tu = $this->user();
        $lpk = $this->user();
        $this->assign($tu, 'school', $one->id, $admin);
        $this->assign($lpk, 'foundation', $foundation->id, $admin);
        $tuHeaders = $this->login($tu);

        foreach (["school/{$two->id}", "foundation/{$foundation->id}"] as $scope) {
            $url = self::ROOT."/scopes/$scope";
            foreach (['profile', 'preview', 'revisions'] as $path) {
                $this->getJson("$url/$path", $tuHeaders)->assertNotFound()->assertHeaderContains('Cache-Control', 'no-store');
            }
            $this->patchJson("$url/draft", $this->draft(), $this->version($tuHeaders, 0))->assertNotFound();
            $this->postJson("$url/submit", [], $this->version($tuHeaders, 0))->assertNotFound();
        }

        $headers = $this->login($lpk);
        $this->getJson(self::ROOT."/scopes/foundation/{$foundation->id}/schools/statuses", $headers)
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.status', 'unreviewed')
            ->assertJsonMissingPath('data.0.draft')->assertJsonMissingPath('data.0.npsn');
        $this->patchJson(self::ROOT."/scopes/school/{$one->id}/draft", $this->draft(), $this->version($headers, 0))->assertNotFound();
        $this->patchJson(self::ROOT."/scopes/foundation/{$foundation->id}/draft", $this->draft(), $this->version($headers, 0))->assertOk();
    }

    public function test_multiple_independent_assignments_and_revocation_with_the_same_session(): void
    {
        $foundation = $this->foundation();
        $school = $this->school('one', $foundation);
        $admin = $this->supervisor();
        $staff = $this->user();
        $grant = $this->assign($staff, 'school', $school->id, $admin);
        $this->assign($staff, 'foundation', $foundation->id, $admin);
        $headers = $this->login($staff);
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertJsonCount(2, 'scopes');
        $this->deleteJson(self::ROOT."/supervisor/memberships/{$grant->id}", [], $this->login($admin))->assertNoContent();
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertJsonCount(1, 'scopes');
        $this->getJson(self::ROOT."/scopes/school/{$school->id}/profile", $headers)->assertNotFound();
        $this->patchJson(self::ROOT."/scopes/school/{$school->id}/draft", $this->draft(), $this->version($headers, 0))->assertNotFound();
        $this->getJson(self::ROOT."/scopes/foundation/{$foundation->id}/profile", $headers)->assertOk();
    }

    public function test_manual_link_opens_without_effect_and_activates_a_new_school_account_once(): void
    {
        config(['mail.default' => 'log']);
        $school = $this->school('pilot');
        $admin = $this->supervisor();
        $headers = $this->login($admin) + ['Idempotency-Key' => 'manual-school-create'];
        $base = self::ROOT.'/supervisor/invitations';
        $email = 'pilot-link@example.test';
        $payload = ['kind' => 'school', 'id' => $school->id, 'email' => $email, 'name' => 'Pilot school staff'];
        $created = $this->postJson("$base/link", $payload, $headers)->assertCreated()
            ->assertJsonPath('role', 'school_admin')->assertJsonPath('delivery', 'manual_link')
            ->assertJsonPath('email_delivery.status', 'not_sent')->assertHeaderContains('Cache-Control', 'no-store');
        $id = $created->json('id');
        $url = $created->json('activation_url');
        $this->assertMatchesRegularExpression('~^https://portal\.example\.test/portal/undangan#token=[a-f0-9]{64}$~', $url);
        $token = substr(parse_url($url, PHP_URL_FRAGMENT), strlen('token='));
        $this->assertSame(hash('sha256', $token), StaffInvitation::findOrFail($id)->token_digest);
        $this->postJson("$base/link", $payload, $headers)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('activation_url', null);
        $this->postJson("$base/link", $payload, array_replace($headers, ['Idempotency-Key' => 'another-create-key']))
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('activation_url', null);
        $this->postJson("$base/$id/send", ['resend' => true], $headers)->assertConflict();
        $this->getJson($base, $headers)->assertOk()->assertJsonMissingPath('data.0.activation_url')->assertDontSee($token);
        $sessions = \App\Models\StaffSession::count();
        foreach (range(1, 2) as $open) {
            $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $this->guest())->assertOk()
                ->assertJsonPath('account', 'new')->assertJsonPath('email', $email)
                ->assertJsonPath('institution.kind', 'school')->assertDontSee($token);
        }
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseCount('staff_sessions', $sessions);
        $this->assertDatabaseCount('organization_memberships', 0);
        $this->assertNull(StaffInvitation::findOrFail($id)->consumed_at);
        $result = $this->accept($token)->assertCreated()->assertJsonPath('user.audience', 'staff');
        $this->getJson(self::ROOT.'/me/scopes', $this->sessionHeaders($result->json()))->assertOk()->assertJsonCount(1, 'scopes');
        $this->accept($token)->assertNotFound();
        $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $this->guest())->assertNotFound();
        $account = User::where('email', $email)->sole();
        $this->assertNull($account->email_verified_at);
        $this->assertNull($account->role);
        $this->getJson(self::ROOT.'/me/scopes', $this->login($account))->assertOk();
        $this->assertDatabaseCount('staff_invitations', 1);
        $this->assertDatabaseCount('organization_memberships', 1);
    }

    public function test_manual_foundation_link_versions_revocation_and_expiry(): void
    {
        $foundation = $this->foundation();
        $admin = $this->supervisor();
        $headers = $this->login($admin);
        $base = self::ROOT.'/supervisor/invitations';
        $payload = ['kind' => 'foundation', 'id' => $foundation->id, 'email' => 'pilot-lpk@example.test', 'name' => 'Pilot LPK staff'];
        $staff = $this->user();
        $this->assign($staff, 'foundation', $foundation->id, $admin);
        $this->postJson("$base/link", $payload, $this->login($staff) + ['Idempotency-Key' => 'unauthorized-create'])->assertForbidden();
        $this->postJson("$base/link", $payload + ['role' => 'super_admin'], $headers + ['Idempotency-Key' => 'wrong-role-create'])->assertUnprocessable();
        $a = $this->postJson("$base/link", $payload, $headers + ['Idempotency-Key' => 'create-foundation-key'])->assertCreated()
            ->assertJsonPath('role', 'foundation_admin')->json();
        $path = "$base/{$a['id']}/link";
        $version = ['link_version' => $a['link_version']];
        $replacement = $headers + ['Idempotency-Key' => 'replace-foundation-key'];
        $b = $this->postJson($path, $version, $replacement)->assertOk()->json();
        $this->postJson($path, $version, $replacement)->assertOk()->assertJsonPath('activation_url', null);
        $this->postJson($path, $version, $headers + ['Idempotency-Key' => 'stale-foundation-key'])->assertConflict();
        $this->accept(substr($a['activation_url'], -64))->assertNotFound();
        $token = substr($b['activation_url'], -64);
        $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $this->guest())->assertOk();
        $this->travel(31)->minutes();
        $this->accept($token)->assertNotFound();
        $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $this->guest())->assertNotFound();
        $headers = $this->login($admin);
        $c = $this->postJson($path, ['link_version' => $b['link_version']], $headers + ['Idempotency-Key' => 'replace-expired-key'])->assertOk()->json();
        $this->deleteJson("$base/{$a['id']}", [], $headers)->assertNoContent();
        $this->accept(substr($c['activation_url'], -64))->assertNotFound();
        $this->postJson(self::ROOT.'/invitations/check', ['token' => substr($c['activation_url'], -64)], $this->guest())->assertNotFound();
        $this->postJson("$base/link", $payload, $headers + ['Idempotency-Key' => 'create-foundation-key'])->assertOk()
            ->assertJsonPath('id', $a['id'])->assertJsonPath('status', 'revoked')->assertJsonPath('activation_url', null);
        $this->assertDatabaseCount('staff_invitations', 1);
        $this->assertDatabaseCount('staff_invitation_deliveries', 3);
    }

    public function test_manual_link_adds_one_foundation_scope_to_the_matching_existing_account(): void
    {
        $admin = $this->supervisor();
        $school = $this->school('pilot');
        $foundation = $this->foundation();
        $account = $this->user();
        $this->assign($account, 'school', $school->id, $admin);
        $originalPassword = $account->password;
        $response = $this->postJson(self::ROOT.'/supervisor/invitations/link', [
            'kind' => 'foundation', 'id' => $foundation->id, 'email' => $account->email, 'name' => $account->name,
        ], $this->login($admin) + ['Idempotency-Key' => 'existing-pilot-link'])->assertCreated();
        $token = substr($response->json('activation_url'), -64);
        $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $this->guest())->assertOk()
            ->assertJsonPath('account', 'sign_in')->assertJsonMissingPath('email');
        $this->accept($token)->assertForbidden();
        $staff = $this->login($account);
        $this->postJson(self::ROOT.'/invitations/check', ['token' => $token], $staff)->assertOk()
            ->assertJsonPath('account', 'matched')->assertJsonMissingPath('email');
        $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token, 'password' => 'Unwanted password change'], $staff)->assertUnprocessable();
        $session = $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token], $staff)->assertCreated()->json();
        $this->getJson(self::ROOT.'/me/scopes', $this->sessionHeaders($session))->assertOk()->assertJsonCount(2, 'scopes');
        $this->getJson(self::ROOT.'/me/scopes', $staff)->assertUnauthorized();
        $this->assertSame($originalPassword, $account->refresh()->password);
        $this->assertDatabaseCount('organization_memberships', 2);
    }

    public function test_invite_expiry_reissue_revocation_and_no_web_delivery_secret(): void
    {
        $admin = $this->supervisor();
        $school = $this->school('one');
        $headers = $this->login($admin);
        $path = self::ROOT.'/supervisor/invitations';
        $payload = ['name' => 'Synthetic TU', 'email' => 'tu@example.test', 'kind' => 'school', 'id' => $school->id];
        $this->postJson($path, $payload + ['role' => 'super_admin'], $headers)->assertUnprocessable();
        $this->postJson($path, $payload + ['role' => 'foundation_admin'], $headers)->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['email' => $admin->email]), $headers)->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['email' => $this->user('adminmpkkaj@example.test')->email]), $headers)->assertUnprocessable();
        $invite = $this->postJson($path, $payload, $headers)->assertCreated()->assertJsonMissingPath('token')->json('id');
        $this->postJson($path, $payload, $headers)->assertConflict();

        $service = app(Invitations::class);
        $old = $service->issueForPrivateHandoff($admin, $invite);
        $fresh = $service->issueForPrivateHandoff($admin, $invite);
        $this->assertSame(hash('sha256', $fresh), StaffInvitation::findOrFail($invite)->token_digest);
        $this->accept($old)->assertNotFound();
        $this->travel(31)->minutes();
        $this->accept($fresh)->assertNotFound();
        $this->deleteJson("$path/$invite", [], $this->login($admin))->assertNoContent();
        $this->accept($fresh)->assertNotFound();
        $this->assertDatabaseHas('staff_audit_events', ['invitation_id' => $invite, 'action' => 'invitation.reissued']);
        $this->assertDatabaseHas('staff_audit_events', ['invitation_id' => $invite, 'action' => 'invitation.revoked']);
    }

    public function test_new_invitation_is_one_time_and_does_not_verify_email_or_grant_a_panel_role(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $service = app(Invitations::class);
        $invite = $service->prepare($admin, new Scope('school', $school->id), ['name' => 'Synthetic TU', 'email' => 'new-tu@example.test']);
        $token = $service->issueForPrivateHandoff($admin, $invite->id);
        $result = $this->accept($token)->assertCreated()->assertJsonPath('user.audience', 'staff');
        $this->accept($token)->assertNotFound();
        $staff = User::where('email', 'new-tu@example.test')->firstOrFail();
        $this->assertNull($staff->email_verified_at);
        $this->assertNull($staff->role);
        $this->assertTrue(Hash::check(self::PASSWORD, $staff->password));
        $this->assertFalse($staff->canAccessPanel(Filament::getPanel('admin')));
        $this->assertDatabaseHas('staff_audit_events', ['invitation_id' => $invite->id, 'action' => 'invitation.accepted']);
        $this->getJson(self::ROOT.'/me/scopes', $this->sessionHeaders($result->json()))->assertJsonCount(1, 'scopes');
    }

    public function test_existing_account_assignment_requires_its_own_session_without_password_reset(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $staff = $this->user();
        $password = $staff->password;
        $service = app(Invitations::class);
        $invite = $service->prepare($admin, new Scope('school', $school->id), ['name' => $staff->name, 'email' => $staff->email]);
        $token = $service->issueForPrivateHandoff($admin, $invite->id);
        $this->accept($token)->assertForbidden();
        $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token], $this->login($admin))->assertForbidden();
        $headers = $this->login($staff);
        $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token, 'password' => self::PASSWORD], $headers)->assertUnprocessable();
        $result = $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token], $headers)->assertCreated();
        $this->assertSame($password, $staff->refresh()->password);
        $this->getJson(self::ROOT.'/me/scopes', $headers)->assertUnauthorized();
        $this->getJson(self::ROOT.'/me/scopes', $this->sessionHeaders($result->json()))->assertJsonCount(1, 'scopes');
    }

    public function test_field_validation_and_conflicting_saves_from_independent_sessions(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $a = $this->user();
        $b = $this->user();
        $this->assign($a, 'school', $school->id, $admin);
        $this->assign($b, 'school', $school->id, $admin);
        $one = $this->login($a);
        $two = $this->login($b);
        $path = self::ROOT."/scopes/school/{$school->id}";
        foreach (['npsn', 'foundation_id', 'is_published', 'verified_by', 'bank_account', 'role', 'dapo_snapshot', 'kode_mpk'] as $field) {
            $this->patchJson("$path/draft", [$field => 'override'], $this->version($one, 0))->assertUnprocessable();
        }
        $this->patchJson("$path/draft", ['contact' => ['website' => 'javascript:alert(1)']], $this->version($one, 0))->assertUnprocessable();
        $this->patchJson("$path/draft", ['about' => ['description' => '<script>invalid</script>']], $this->version($one, 0))->assertUnprocessable();
        $this->patchJson("$path/draft", ['contact' => ['phone' => '0123']], $one)->assertStatus(428);
        $this->patchJson("$path/draft", ['contact' => ['phone' => '0123']], $this->version($one, 0))
            ->assertOk()->assertJsonPath('version', 1)->assertJsonPath('missing_for_submit.0', 'contact.address');
        $this->patchJson("$path/draft", $this->draft(), $this->version($two, 0))->assertStatus(412);
        $this->getJson("$path/preview", $two)->assertOk()->assertJsonPath('draft.contact.phone', '0123');
        $this->assertDatabaseCount('organization_profiles', 1);
    }

    public function test_submission_feedback_resubmission_and_approval_preserve_public_records(): void
    {
        $foundation = $this->foundation();
        $school = $this->school('one', $foundation);
        $rawSchool = $school->refresh()->getRawOriginal();
        $rawFoundation = $foundation->refresh()->getRawOriginal();
        $admin = $this->supervisor();
        $staff = $this->user();
        $this->assign($staff, 'school', $school->id, $admin);
        $this->assign($staff, 'foundation', $foundation->id, $admin);
        $a = $this->login($staff);
        $operator = $this->login($admin);
        foreach (['school' => $school->id, 'foundation' => $foundation->id] as $kind => $id) {
            $path = self::ROOT."/scopes/$kind/$id";
            $review = self::ROOT."/supervisor/scopes/$kind/$id/review";
            $key = ['Idempotency-Key' => 'synthetic-submission-'.$kind];
            $this->patchJson("$path/draft", ['about' => ['description' => 'Incomplete']], $this->version($a, 0))->assertOk();
            $this->postJson("$path/submit", [], $this->version($a, 1) + $key)->assertUnprocessable();
            $this->patchJson("$path/draft", $this->draft(), $this->version($a, 1))->assertOk()->assertHeader('ETag', '"2"');
            $this->postJson("$path/submit", [], $this->version($a, 2) + $key)->assertOk()->assertJsonPath('version', 3);
            $this->postJson("$path/submit", [], $this->version($a, 2) + $key)->assertOk()->assertJsonPath('version', 3);
            $this->postJson("$path/submit", [], $this->version($a, 3) + $key)->assertConflict();
            $this->patchJson("$path/draft", $this->draft(), $this->version($a, 3))->assertConflict();
            $this->postJson($review, ['decision' => 'needs_changes', 'feedback' => 'Confirm the contact.'], $this->version($operator, 3))
                ->assertOk()->assertJsonPath('feedback', 'Confirm the contact.');
            $this->getJson("$path/revisions", $a)->assertOk()->assertJsonPath('revisions.data.0.feedback', 'Confirm the contact.');
            $this->patchJson("$path/draft", ['contact' => ['phone' => '123']], $this->version($a, 4))->assertOk()->assertJsonPath('version', 5);
            $this->postJson("$path/submit", [], $this->version($a, 5) + ['Idempotency-Key' => 'synthetic-resubmission-'.$kind])->assertOk()->assertJsonPath('version', 6);
            $this->postJson($review, ['decision' => 'approved', 'feedback' => 'Ready for a separate publication review.'], $this->version($operator, 6))
                ->assertOk()->assertJsonPath('status', 'approved');
        }
        $this->assertDatabaseCount('organization_profiles', 2);
        $this->assertDatabaseCount('profile_revisions', 8);
        $this->assertSame('02123', ProfileRevision::where('status', 'submitted')->oldest('id')->firstOrFail()->snapshot['contact']['phone']);
        $this->assertSame($rawSchool, $school->refresh()->getRawOriginal());
        $this->assertSame($rawFoundation, $foundation->refresh()->getRawOriginal());
        $this->getJson('/api/schools')->assertOk()->assertExactJson([])->assertHeader('X-EMPK-Publication', 'strict-v1');
        $this->getJson('/api/foundations')->assertOk()->assertExactJson([]);
        $this->getJson("/api/schools/{$school->slug}")->assertNotFound();
        $this->getJson("/api/foundations/{$foundation->slug}")->assertNotFound();
    }

    public function test_invalid_invitation_attempts_are_throttled_without_caching(): void
    {
        $invalid = str_repeat('a', 64);
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->accept($invalid)->assertNotFound();
        }
        $this->accept($invalid)->assertTooManyRequests()->assertHeaderContains('Cache-Control', 'no-store');
    }

    public function test_filament_prepares_an_invite_without_displaying_a_delivery_code(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListStaffInvitations::class)
            ->callAction('prepare', data: ['kind' => 'school', 'scope_id' => $school->id, 'name' => 'Synthetic operator', 'email' => 'fixture@example.test'])
            ->assertHasNoActionErrors();
        $invite = StaffInvitation::firstOrFail();
        $this->assertSame($school->id, $invite->school_id);
        $this->assertNull($invite->token_digest);
        $this->artisan('staff:issue-invitation', ['invitation' => $invite->id, '--actor' => $admin->id, '--no-interaction' => true])
            ->expectsOutput('A private interactive terminal is required.')
            ->assertFailed();
        $this->assertNull($invite->refresh()->token_digest);
    }

    public function test_send_requires_an_active_supervisor_and_a_key(): void
    {
        $school = $this->school('one');
        $admin = $this->supervisor();
        $staff = $this->user();
        $this->assign($staff, 'school', $school->id, $admin);
        $payload = ['name' => 'Synthetic recipient', 'email' => 'mail-test@example.test', 'kind' => 'school', 'id' => $school->id, 'send' => true];
        $route = self::ROOT.'/supervisor/invitations';
        $staffHeaders = $this->login($staff);
        $adminHeaders = $this->login($admin);
        $this->postJson($route, $payload, $staffHeaders + ['Idempotency-Key' => 'send-fixture-key-00'])->assertForbidden();
        $this->postJson($route, $payload, $adminHeaders)->assertUnprocessable();
        $this->postJson($route, $payload + ['role' => 'super_admin'], $adminHeaders + ['Idempotency-Key' => 'send-fixture-key-00'])->assertUnprocessable();
        $invite = $this->postJson($route, array_replace($payload, ['send' => false]), $adminHeaders)->assertCreated()->json('id');
        $this->postJson("$route/$invite/send", [], $staffHeaders + ['Idempotency-Key' => 'send-fixture-key-00'])->assertForbidden();
        $this->assertDatabaseCount('staff_invitation_deliveries', 0);
    }

    public function test_email_is_private_and_double_click_does_not_send_twice(): void
    {
        $school = $this->school('one');
        $transport = $this->smtpFixture();
        $admin = $this->supervisor();
        $headers = $this->login($admin) + ['Idempotency-Key' => 'first-mail-attempt-key'];
        $route = self::ROOT.'/supervisor/invitations';
        $payload = ['name' => 'Synthetic recipient', 'email' => 'mail-test@example.test', 'kind' => 'school', 'id' => $school->id, 'send' => true];
        $result = $this->postJson($route, $payload, $headers)->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('role', 'school_admin')
            ->assertJsonPath('email_delivery.status', 'provider_accepted')->assertHeaderContains('Cache-Control', 'no-store');
        $id = $result->json('id');
        $this->postJson($route, $payload, $headers)->assertOk()->assertJsonPath('id', $id);
        $this->postJson("$route/$id/send", [], $this->login($admin) + ['Idempotency-Key' => 'extra-mail-attempt-key'])->assertOk();
        $this->assertCount(1, $transport->messages());
        $code = $this->mailCode($transport, 'mail-test@example.test', 'Synthetic School one', 'Petugas TU Sekolah');
        $this->assertStringNotContainsString($code, $result->getContent());
        $this->getJson($route, $headers)->assertOk()->assertJsonPath('data.0.email_delivery.status', 'provider_accepted')->assertDontSee($code);
        $this->assertSame(hash('sha256', $code), StaffInvitation::findOrFail($id)->token_digest);
        $this->accept($code)->assertCreated()->assertJsonPath('user.audience', 'staff');
        $this->accept($code)->assertNotFound();
        $this->getJson($route, $headers)->assertOk()->assertJsonPath('data.0.status', 'accepted');
        $this->assertDatabaseCount('organization_memberships', 1);
        $this->assertDatabaseHas('users', ['email' => 'mail-test@example.test', 'email_verified_at' => null, 'role' => null]);
    }

    public function test_smtp_unavailable_keeps_pending_and_does_not_generate_a_code(): void
    {
        config(['mail.default' => 'log']);
        $admin = $this->supervisor();
        $foundation = $this->foundation();
        $headers = $this->login($admin) + ['Idempotency-Key' => 'disabled-mail-attempt'];
        $route = self::ROOT.'/supervisor/invitations';
        $payload = ['name' => 'Synthetic recipient', 'email' => 'mail-test@example.test', 'kind' => 'foundation', 'id' => $foundation->id, 'send' => true];
        $id = $this->postJson($route, $payload, $headers)->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('email_delivery.status', 'failed')
            ->assertJsonPath('email_delivery.error', 'smtp_unavailable')->assertJsonPath('expires_at', null)->json('id');
        $this->postJson($route, $payload, $headers)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('staff_invitation_deliveries', 1);
        try {
            app(Invitations::class)->issueForPrivateHandoff($admin, $id);
            $this->fail('Email-managed invitations cannot issue a code through the terminal.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertNull(StaffInvitation::findOrFail($id)->token_digest);
        $this->assertDatabaseCount('organization_memberships', 0);
    }

    public function test_failed_transport_and_resend_preserve_the_existing_accounts_other_scope(): void
    {
        $admin = $this->supervisor();
        $school = $this->school('one');
        $foundation = $this->foundation();
        $staff = $this->user();
        $password = $staff->password;
        $this->assign($staff, 'school', $school->id, $admin);
        $transport = $this->smtpFixture(throws: true);
        $route = self::ROOT.'/supervisor/invitations';
        $a = $this->login($admin);
        $payload = ['name' => $staff->name, 'email' => $staff->email, 'kind' => 'foundation', 'id' => $foundation->id, 'send' => true];
        $id = $this->postJson($route, $payload, $a + ['Idempotency-Key' => 'failed-first-attempt'])->assertCreated()
            ->assertJsonPath('email_delivery.error', 'transport_error')->assertDontSee('Transport detail sentinel')->json('id');
        $this->assertCount(0, $transport->messages());
        $this->assertNull(StaffInvitation::findOrFail($id)->token_digest);

        $transport = $this->smtpFixture();
        $this->postJson("$route/$id/send", [], $a + ['Idempotency-Key' => 'retry-after-failure'])->assertOk()
            ->assertJsonPath('email_delivery.status', 'provider_accepted');
        $previous = $this->mailCode($transport, $staff->email, $foundation->name, 'Petugas Yayasan / LPK');
        $this->assertStringContainsString('Masuk dengan akun eMPK', $transport->messages()->last()->getOriginalMessage()->getTextBody());
        $this->postJson("$route/$id/send", ['resend' => true], $a + ['Idempotency-Key' => 'new-resend-attempt-1'])->assertTooManyRequests()->assertHeader('Retry-After', '30');
        $this->travel(31)->seconds();
        $this->postJson("$route/$id/send", ['resend' => true], $a + ['Idempotency-Key' => 'new-resend-attempt-1'])->assertOk();
        $current = $this->mailCode($transport, $staff->email, $foundation->name, 'Petugas Yayasan / LPK');
        $this->assertNotSame($previous, $current);
        $this->accept($previous)->assertNotFound();
        $this->accept($current)->assertForbidden();
        $this->postJson(self::ROOT.'/invitations/accept', ['token' => $current], $this->login($staff))->assertCreated();
        $this->assertSame($password, $staff->refresh()->password);
        $this->getJson(self::ROOT.'/me/scopes', $this->login($staff))->assertJsonCount(2, 'scopes');
        $this->assertDatabaseCount('organization_memberships', 2);
    }

    public function test_interrupted_attempt_can_be_reissued_then_revoked(): void
    {
        $admin = $this->supervisor();
        $school = $this->school('one');
        $header = $this->login($admin);
        $route = self::ROOT.'/supervisor/invitations';
        $payload = ['name' => 'Synthetic recipient', 'email' => 'mail-interrupted@example.test', 'kind' => 'school', 'id' => $school->id];
        $id = $this->postJson($route, $payload, $header)->assertCreated()->json('id');
        $invite = StaffInvitation::findOrFail($id);
        $oldCode = app(Invitations::class)->issueForPrivateHandoff($admin, $id);
        $attempt = $invite->deliveries()->create(['requested_by' => $admin->id, 'request_digest' => hash('sha256', 'interrupted-attempt-1'), 'status' => 'sending']);
        $this->postJson("$route/$id/send", ['resend' => true], $header + ['Idempotency-Key' => 'interrupted-attempt-2'])
            ->assertAccepted()->assertJsonPath('email_delivery.status', 'sending');
        $this->travel(4)->minutes();
        $this->getJson($route, $header)->assertOk()->assertJsonPath('data.0.email_delivery.error', 'delivery_interrupted');
        $transport = $this->smtpFixture();
        $this->postJson("$route/$id/send", ['resend' => true], $header + ['Idempotency-Key' => 'interrupted-attempt-2'])->assertOk();
        $this->assertSame('failed', $attempt->refresh()->status);
        $this->accept($oldCode)->assertNotFound();
        $code = $this->mailCode($transport, $payload['email'], 'Synthetic School one', 'Petugas TU Sekolah');
        $this->deleteJson("$route/$id", [], $header)->assertNoContent();
        $this->accept($code)->assertNotFound();
        $this->getJson($route, $header)->assertOk()->assertJsonPath('data.0.status', 'revoked')
            ->assertJsonPath('data.0.email_delivery.status', 'provider_accepted');
    }

    private function smtpFixture(bool $throws = false): ArrayTransport
    {
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'sender@smtp.example.test',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.scheme' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.username' => 'synthetic',
            'mail.mailers.smtp.password' => 'synthetic',
        ]);
        $transport = new ArrayTransport;
        app(MailManager::class)->extend('smtp', function (array $config) use ($transport, $throws) {
            $this->assertSame(true, $config['require_tls']);
            $this->assertSame(true, $config['verify_peer']);
            $this->assertSame(12, $config['timeout']);
            if ($throws) {
                throw new \RuntimeException('Transport detail sentinel');
            }

            return $transport;
        });

        return $transport;
    }

    private function mailCode(ArrayTransport $transport, string $recipient, string $institution, string $role): string
    {
        $message = $transport->messages()->last()->getOriginalMessage();
        $this->assertSame([$recipient], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $body = $message->getTextBody();
        $this->assertStringContainsString('Lembaga: '.$institution, $body);
        $this->assertStringContainsString('Peran: '.$role, $body);
        $this->assertStringContainsString('Buka '.self::ORIGIN.'/portal/undangan'."\n", $body);
        $this->assertStringContainsString('Kode berlaku selama 30 menit', $body);
        $this->assertSame(1, preg_match('/^Kode sekali pakai: ([a-f0-9]{64})$/m', $body, $match));

        return $match[1];
    }

    private function school(string $slug, ?Foundation $foundation = null): School
    {
        return School::create(['nama' => 'Synthetic School '.$slug, 'slug' => 'test-'.$slug, 'jenjang' => 'SMA', 'npsn' => 'TEST-NPSN', 'foundation_id' => $foundation?->id]);
    }

    private function foundation(): Foundation
    {
        return Foundation::create(['name' => 'Synthetic Foundation', 'slug' => 'synthetic-lpk']);
    }

    private function supervisor(string $role = 'super_admin'): User
    {
        return User::factory()->create(['role' => $role, 'panel_activated_at' => now(), 'password' => Hash::make(self::PASSWORD)]);
    }

    private function user(?string $email = null): User
    {
        return User::factory()->unverified()->create(array_filter(['email' => $email, 'password' => Hash::make(self::PASSWORD)]));
    }

    private function assign(User $user, string $kind, int $id, User $admin): OrganizationMembership
    {
        $scope = new Scope($kind, $id);

        return OrganizationMembership::create($scope->keys() + ['role' => $scope->role(), 'activated_at' => now(), 'user_id' => $user->id, 'granted_by' => $admin->id]);
    }

    private function headers(): array
    {
        return ['X-Staff-BFF-Key' => config('staff.bff_key'), 'Origin' => self::ORIGIN];
    }

    private function guest(): array
    {
        $csrf = $this->getJson(self::ROOT.'/csrf', $this->headers())->assertOk()->json('csrf');

        return $this->headers() + ['X-Staff-CSRF' => $csrf];
    }

    private function login(User $user): array
    {
        $result = $this->postJson(self::ROOT.'/session', $this->credentials($user), $this->guest())->assertCreated()->json();

        return $this->sessionHeaders($result);
    }

    private function credentials(User $user): array
    {
        return ['email' => $user->email, 'password' => self::PASSWORD];
    }

    private function sessionHeaders(array $result): array
    {
        return $this->headers() + ['Authorization' => 'Bearer '.$result['token'], 'X-Staff-CSRF' => $result['csrf']];
    }

    private function version(array $headers, int $version): array
    {
        return $headers + ['If-Match' => '"'.$version.'"'];
    }

    private function accept(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::ROOT.'/invitations/accept', ['token' => $token, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD], $this->guest());
    }

    private function draft(): array
    {
        return ['contact' => ['address' => 'Synthetic Address', 'phone' => '02123'], 'about' => ['description' => 'Synthetic profile', 'programs' => ['Program A']], 'facilities' => ['items' => ['Library']]];
    }
}
