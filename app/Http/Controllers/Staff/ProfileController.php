<?php

namespace App\Http\Controllers\Staff;

use App\Models\OrganizationMembership;
use App\Models\OrganizationProfile;
use App\Models\StaffSession;
use App\Policies\StaffScopePolicy;
use App\Staff\DraftSections;
use App\Staff\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProfileController
{
    public function __construct(private StaffScopePolicy $policy, private DraftSections $sections) {}

    public function scopes(Request $request): JsonResponse
    {
        $session = $this->session($request);
        $rows = $session->audience === 'staff'
            ? OrganizationMembership::where('user_id', $session->user_id)->whereNull('revoked_at')->orderBy('id')->get()
            : collect();
        $scopes = $rows->map(function (OrganizationMembership $membership): array {
            $scope = $membership->school_id
                ? new Scope('school', $membership->school_id)
                : new Scope('foundation', $membership->foundation_id);

            return [
                'identity' => $scope->identity(),
                'role' => $membership->role,
                'status' => $this->profile($scope)?->status ?? 'unreviewed',
            ];
        });

        return response()->json(['audience' => $session->audience, 'scopes' => $scopes]);
    }

    public function show(Request $request, string $kind, int $id): JsonResponse
    {
        $scope = new Scope($kind, $id);
        $this->policy->requireMembership($this->session($request), $scope);

        return $this->profileResponse($scope);
    }

    public function preview(Request $request, string $kind, int $id): JsonResponse
    {
        return $this->show($request, $kind, $id);
    }

    public function supervisorPreview(string $kind, int $id): JsonResponse
    {
        return $this->profileResponse(new Scope($kind, $id), readOnly: true);
    }

    public function revisions(Request $request, string $kind, int $id): JsonResponse
    {
        $scope = new Scope($kind, $id);
        $this->policy->requireMembership($this->session($request), $scope);
        $profile = $this->profile($scope);

        return response()->json(['revisions' => $profile
            ? $profile->revisions()->orderByDesc('version')->paginate(20, ['version', 'status', 'feedback', 'created_at'])->through(
                fn ($revision) => $revision->only(['version', 'status', 'feedback', 'created_at']),
            )
            : ['data' => [], 'total' => 0]]);
    }

    public function linkedSchools(Request $request, int $id): JsonResponse
    {
        $scope = new Scope('foundation', $id);
        $this->policy->requireMembership($this->session($request), $scope);

        return response()->json(DB::table('schools')->where('schools.foundation_id', $id)
            ->leftJoin('organization_profiles', 'schools.id', '=', 'organization_profiles.school_id')
            ->select('schools.id', 'schools.nama as name')
            ->selectRaw("COALESCE(organization_profiles.status, 'unreviewed') AS status")
            ->orderBy('schools.id')->paginate(50));
    }

    public function save(Request $request, string $kind, int $id): JsonResponse
    {
        $scope = new Scope($kind, $id);
        $session = $this->session($request);
        $this->policy->requireMembership($session, $scope);
        $version = $this->version($request);
        $changes = $this->sections->validate($request->json()->all());
        $profile = DB::transaction(function () use ($scope, $session, $version, $changes) {
            $this->policy->requireMembership($session, $scope, lock: true);
            $profile = OrganizationProfile::firstOrCreate($scope->keys(), [
                'draft' => [],
                'updated_by' => $session->user_id,
            ]);
            $profile = OrganizationProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            abort_unless($profile->version === $version, 412, 'Reload the draft before saving.');
            abort_unless(in_array($profile->status, ['draft', 'needs_changes'], true), 409, 'The submitted version is locked.');
            $draft = $profile->draft;
            foreach ($changes as $section => $values) {
                $draft[$section] = array_replace($draft[$section] ?? [], $values);
            }

            return $this->advance($profile, $session, ['draft' => $draft, 'status' => 'draft']);
        }, 3);

        return $this->profileResponse($scope, $profile);
    }

    public function submit(Request $request, string $kind, int $id): JsonResponse
    {
        $scope = new Scope($kind, $id);
        $session = $this->session($request);
        $this->policy->requireMembership($session, $scope);
        $version = $this->version($request);
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{16,80}\z/', $key), 422, 'Provide an idempotency key.');
        $digest = hash('sha256', $key);

        $revision = DB::transaction(function () use ($scope, $session, $version, $digest) {
            $this->policy->requireMembership($session, $scope, lock: true);
            $profile = OrganizationProfile::where($scope->keys())->lockForUpdate()->first();
            abort_unless($profile, 409, 'Save a draft before submitting.');
            $replayed = $profile->revisions()->where('actor_id', $session->user_id)->where('submit_key_digest', $digest)->first();
            if ($replayed) {
                abort_unless((int) $replayed->request_version === $version, 409, 'Idempotency key already used.');

                return $replayed;
            }
            abort_unless($profile->version === $version, 412, 'Reload the draft before submitting.');
            abort_unless($profile->status === 'draft', 409, 'The draft cannot be submitted in its current state.');
            $this->sections->requireComplete($profile->draft);
            $this->advance($profile, $session, ['status' => 'submitted', 'feedback' => null]);

            return $profile->revisions()->create([
                'actor_id' => $session->user_id,
                'version' => $profile->version,
                'status' => 'submitted',
                'snapshot' => $profile->draft,
                'submit_key_digest' => $digest,
                'request_version' => $version,
            ]);
        }, 3);

        return response()->json($revision->only(['version', 'status', 'created_at']))->setEtag((string) $revision->version);
    }

    public function review(Request $request, string $kind, int $id): JsonResponse
    {
        $scope = new Scope($kind, $id);
        $session = $this->session($request);
        $version = $this->version($request);
        $input = $request->validate(['decision' => 'required|in:needs_changes,approved', 'feedback' => 'required|string|max:1800']);
        abort_unless(strip_tags($input['feedback']) === $input['feedback'], 422, 'Use plain text feedback.');
        $profile = DB::transaction(function () use ($scope, $session, $version, $input) {
            $profile = OrganizationProfile::where($scope->keys())->lockForUpdate()->firstOrFail();
            abort_unless($profile->version === $version, 412, 'Reload the submission before reviewing.');
            abort_unless($profile->status === 'submitted', 409, 'Only submitted drafts can be reviewed.');
            $this->advance($profile, $session, ['status' => $input['decision'], 'feedback' => $input['feedback']]);
            $profile->revisions()->create([
                'actor_id' => $session->user_id,
                'version' => $profile->version,
                'status' => $profile->status,
                'feedback' => $profile->feedback,
            ]);

            return $profile;
        }, 3);

        return $this->profileResponse($scope, $profile, readOnly: true);
    }

    private function profileResponse(Scope $scope, ?OrganizationProfile $profile = null, bool $readOnly = false): JsonResponse
    {
        $profile ??= $this->profile($scope);
        $version = $profile?->version ?? 0;

        return response()->json([
            'identity' => $scope->identity(),
            'status' => $profile?->status ?? 'unreviewed',
            'version' => $version,
            'draft' => (object) ($profile?->draft ?? []),
            'feedback' => $profile?->feedback,
            'updated_at' => $profile?->updated_at?->toISOString(),
            'missing_for_submit' => $this->sections->missing($profile?->draft ?? []),
            'read_only' => $readOnly || in_array($profile?->status, ['submitted', 'approved'], true),
        ])->setEtag((string) $version);
    }

    private function advance(OrganizationProfile $profile, StaffSession $session, array $changes): OrganizationProfile
    {
        $version = $profile->version;
        $profile->fill($changes + ['version' => $version + 1, 'updated_by' => $session->user_id]);
        $dirty = $profile->getDirty();
        $changed = OrganizationProfile::whereKey($profile->id)->where('version', $version)->update($dirty);
        abort_unless($changed === 1, 412, 'Reload the draft before retrying.');

        return $profile->refresh();
    }

    private function profile(Scope $scope): ?OrganizationProfile
    {
        return OrganizationProfile::where($scope->keys())->first();
    }

    private function version(Request $request): int
    {
        abort_unless(preg_match('/\A"(0|[1-9][0-9]{0,8})"\z/', (string) $request->header('If-Match'), $parts), 428, 'Provide the current version in If-Match.');

        return (int) $parts[1];
    }

    private function session(Request $request): StaffSession
    {
        return $request->attributes->get('staff_session');
    }
}
