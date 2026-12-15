<?php

namespace App\Filament\Resources\LeadSources\RelationManagers;

use App\Enums\SourceDriver;
use App\Models\LeadSource;
use App\Models\MetaLeadForm;
use App\Models\SourceFieldMapping;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps a Meta form's question keys, or a Google Ads lead form's column IDs,
 * to FynnHub fields. A mapping for one Meta form overrides a source-wide
 * mapping of the same question.
 */
class FieldMappingsRelationManager extends RelationManager
{
    protected static string $relationship = 'fieldMappings';

    protected static ?string $title = 'Field mappings';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var LeadSource $ownerRecord */
        return in_array($ownerRecord->driver, [SourceDriver::MetaLeadAds, SourceDriver::GoogleAdsLeadForms], true) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('external_field')
                    ->label('Question key')
                    ->required()
                    ->maxLength(150)
                    ->helperText(fn (): string => $this->isGoogleAds()
                        ? 'The column_id Google sends for the question. Standard columns such as FULL_NAME and PHONE_NUMBER are mapped already; the inbound message of a test lead lists every column_id.'
                        : 'The field name Meta sends, for example "full_name" or a custom question key.'),
                Select::make('target_field')
                    ->label('FynnHub field')
                    ->options(SourceFieldMapping::TargetFields)
                    ->required(),
                Select::make('meta_lead_form_id')
                    ->label('Only for form')
                    ->options(fn (): array => MetaLeadForm::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('All forms of this source')
                    ->searchable()
                    ->visible(fn (): bool => ! $this->isGoogleAds()),
            ]);
    }

    private function isGoogleAds(): bool
    {
        /** @var LeadSource $source */
        $source = $this->getOwnerRecord();

        return $source->driver === SourceDriver::GoogleAdsLeadForms;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('external_field')->label('Question key')->fontFamily('mono')->searchable(),
                TextColumn::make('target_field')
                    ->label('FynnHub field')
                    ->formatStateUsing(fn (string $state): string => SourceFieldMapping::TargetFields[$state] ?? $state),
                TextColumn::make('form.name')->label('Form')->placeholder('All forms'),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
