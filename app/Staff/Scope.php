<?php

namespace App\Staff;

use Illuminate\Support\Facades\DB;

final readonly class Scope
{
    public function __construct(public string $kind, public int $id)
    {
        abort_unless(in_array($kind, ['school', 'foundation'], true) && $id > 0, 404);
    }

    public function column(): string
    {
        return $this->kind.'_id';
    }

    public function keys(): array
    {
        return ['school_id' => $this->kind === 'school' ? $this->id : null, 'foundation_id' => $this->kind === 'foundation' ? $this->id : null];
    }

    public function role(): string
    {
        return $this->kind.'_admin';
    }

    public function identity(): array
    {
        $fields = $this->kind === 'school'
            ? ['id', 'nama as name', 'slug', 'npsn', 'kode_mpk as code', 'foundation_id']
            : ['id', 'name', 'slug', 'kode as code'];
        $row = DB::table($this->kind === 'school' ? 'schools' : 'foundations')->select($fields)->find($this->id);
        abort_unless($row, 404);

        return ['kind' => $this->kind] + (array) $row;
    }
}
