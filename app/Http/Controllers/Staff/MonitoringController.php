<?php

namespace App\Http\Controllers\Staff;

use App\Staff\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MonitoringController
{
    public function summary(): JsonResponse
    {
        $summary = [];
        foreach (['school', 'foundation'] as $kind) {
            $summary[$kind] = $this->institutions($kind)
                ->selectRaw("COALESCE(organization_profiles.status, 'unreviewed') AS status, COUNT(*) AS total")
                ->groupByRaw("COALESCE(organization_profiles.status, 'unreviewed')")
                ->pluck('total', 'status')->map(fn ($total) => (int) $total);
        }

        return response()->json($summary);
    }

    public function statuses(Request $request): JsonResponse
    {
        $input = $request->validate(['kind' => 'required|in:school,foundation', 'status' => 'sometimes|in:unreviewed,draft,submitted,needs_changes,approved']);
        $kind = $input['kind'];
        $table = $kind === 'school' ? 'schools' : 'foundations';
        $name = $kind === 'school' ? 'nama' : 'name';
        $query = $this->institutions($kind)->select("$table.id", "$table.$name as name", 'organization_profiles.version', 'organization_profiles.updated_at')
            ->selectRaw("COALESCE(organization_profiles.status, 'unreviewed') AS status");
        if (isset($input['status'])) {
            $query->whereRaw("COALESCE(organization_profiles.status, 'unreviewed') = ?", [$input['status']]);
        }

        return response()->json($query->orderBy("$table.id")->paginate(50)->withQueryString());
    }

    public function memberships(Request $request): JsonResponse
    {
        $input = $request->validate(['kind' => 'required|in:school,foundation', 'id' => 'required|integer|min:1']);
        $scope = new Scope($input['kind'], $input['id']);
        $scope->identity();

        return response()->json(DB::table('organization_memberships')->where($scope->keys())->orderByDesc('id')
            ->paginate(50, ['id', 'user_id', 'role', 'activated_at', 'revoked_at']));
    }

    private function institutions(string $kind): \Illuminate\Database\Query\Builder
    {
        $table = $kind === 'school' ? 'schools' : 'foundations';

        return DB::table($table)->leftJoin('organization_profiles', "$table.id", '=', "organization_profiles.{$kind}_id");
    }
}
