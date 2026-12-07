<?php

namespace App\Filament\Resources\StaffInvitationResource\Pages;

use App\Filament\Resources\StaffInvitationResource;
use App\Staff\Invitations;
use App\Staff\Scope;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;

class ListStaffInvitations extends ListRecords
{
    protected static string $resource = StaffInvitationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('prepare')
                ->label('Undang Petugas')
                ->form([
                    Select::make('kind')->label('Jenis lembaga')->options(['school' => 'Sekolah / TU', 'foundation' => 'Yayasan / LPK'])
                        ->required()->live()->afterStateUpdated(fn (Set $set) => $set('scope_id', null)),
                    Select::make('scope_id')->label('Lembaga')->required()->searchable()
                        ->getSearchResultsUsing(function (Get $get, string $search): array {
                            $kind = $get('kind');
                            abort_unless(StaffInvitationResource::canViewAny(), 403);
                            if (! in_array($kind, ['school', 'foundation'], true)) {
                                return [];
                            }
                            $table = $kind === 'school' ? 'schools' : 'foundations';
                            $name = $kind === 'school' ? 'nama' : 'name';

                            return DB::table($table)->where($name, 'like', '%'.$search.'%')
                                ->orderBy($name)->limit(30)->pluck($name, 'id')->all();
                        })
                        ->getOptionLabelUsing(function (Get $get, $value): ?string {
                            abort_unless(StaffInvitationResource::canViewAny(), 403);

                            return $value && $get('kind') ? (new Scope($get('kind'), (int) $value))->identity()['name'] : null;
                        }),
                    TextInput::make('name')->label('Nama petugas')->required()->maxLength(120),
                    TextInput::make('email')->label('Email pribadi petugas')->email()->required()->maxLength(254),
                ])
                ->action(function (array $data, Invitations $invitations): void {
                    abort_unless(StaffInvitationResource::canViewAny(), 403);
                    $invite = $invitations->prepare(Filament::auth()->user(), new Scope($data['kind'], $data['scope_id']), $data);
                    Notification::make()->success()->title('Undangan disiapkan')
                        ->body('ID: '.$invite->id.' · Operator menyerahkan kode melalui terminal privat.')
                        ->send();
                }),
        ];
    }
}
