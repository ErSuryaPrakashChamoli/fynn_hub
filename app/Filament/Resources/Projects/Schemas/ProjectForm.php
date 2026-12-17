<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Support\TeamMembers;
use App\Services\Finance\BillingProfile;
use App\Support\Tenancy\TenantContext;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProjectForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Project')
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->searchable()
                            ->disabledOn('edit'),
                        TextInput::make('name')->required()->maxLength(200),
                        Select::make('manager_user_id')
                            ->label('Project manager')
                            ->options(fn (): array => TeamMembers::options(Permission::ManageDelivery))
                            ->searchable(),
                        Textarea::make('description')->rows(3)->maxLength(5000)->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Dates and budget')
                    ->schema([
                        DatePicker::make('starts_on')->label('Starts on'),
                        DatePicker::make('due_on')->label('Due on')->afterOrEqual('starts_on'),
                        TextInput::make('budget')->numeric()->minValue(0)->maxValue(9_999_999_999),
                        TextInput::make('currency')
                            ->length(3)
                            ->regex('/^[A-Z]{3}$/')
                            ->default(fn (): string => BillingProfile::for(TenantContext::organization())->currency)
                            ->helperText('Milestone invoices use this currency.'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
