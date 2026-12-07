<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StaffInvitationResource\Pages\ListStaffInvitations;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Staff\Invitations;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class StaffInvitationResource extends Resource
{
    protected static ?string $model = StaffInvitation::class;

    protected static ?string $navigationLabel = 'Petugas & Undangan';

    protected static ?string $navigationIcon = 'heroicon-o-user-plus';

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->canManagePanelContent() && filled(config('staff.bff_key'));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('ID undangan')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('name')->label('Petugas')->searchable(),
                Tables\Columns\TextColumn::make('school_id')->label('ID Sekolah'),
                Tables\Columns\TextColumn::make('foundation_id')->label('ID LPK'),
                Tables\Columns\TextColumn::make('state')->label('Status')->state(fn (StaffInvitation $record) => match (true) {
                    $record->consumed_at !== null => 'Diterima',
                    $record->revoked_at !== null => 'Dicabut',
                    $record->expires_at?->isPast() ?? false => 'Kedaluwarsa',
                    $record->expires_at !== null => 'Siap diklaim',
                    default => 'Menunggu penyerahan privat',
                }),
                Tables\Columns\TextColumn::make('expires_at')->label('Berlaku sampai')->dateTime(),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                Tables\Actions\Action::make('revoke')
                    ->label('Cabut undangan')
                    ->visible(fn (StaffInvitation $record) => static::canViewAny() && $record->pending_key !== null)
                    ->requiresConfirmation()
                    ->action(function (StaffInvitation $record, Invitations $invitations): void {
                        $invitations->revokeInvitation(Filament::auth()->user(), $record->id);
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStaffInvitations::route('/')];
    }
}
