<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use ToneGabes\Filament\Icons\Enums\Phosphor;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('individualCounsellingLogs'))
            ->columns([
                TextColumn::make('client_code')
                    ->label('Code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable(),
                TextColumn::make('phone')
                    ->searchable(),
                IconColumn::make('intakes')
                    ->label('Intake Form')
                    ->state(fn ($record) => filled(
                        $record->intake_version === 'v1'
                            ? $record->intake?->signature_date
                            : $record->intakeV2?->signature_date))
                    ->boolean(),
                IconColumn::make('consent.signature')
                    ->label('Consent')
                    ->state(fn ($record) => filled($record->consent?->signature))
                    ->boolean(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('sessionPlans')
                    ->label('Session plans')
                    ->icon(Phosphor::Notepad)
                    ->url(fn (Client $record): string => ClientResource::getUrl('session-plans', ['record' => $record])),
                Action::make('progressJourneys')
                    ->label('Progress journey')
                    ->icon(Phosphor::Path)
                    ->url(fn (Client $record): string => ClientResource::getUrl('progress-journeys', ['record' => $record])),
                Action::make('downloadAllSessionReports')
                    ->label('Download all session reports')
                    ->icon(Phosphor::FileZip)
                    ->visible(fn (Client $record): bool => $record->individual_counselling_logs_count > 0)
                    ->action(fn (Client $record) => ViewClient::downloadAllSessionReports($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
