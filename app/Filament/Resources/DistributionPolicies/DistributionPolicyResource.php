<?php

namespace App\Filament\Resources\DistributionPolicies;

use App\Filament\Resources\DistributionPolicies\Pages\CreateDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\EditDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\ListDistributionPolicies;
use App\Filament\Resources\DistributionPolicies\Pages\ReplayDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\RelationManagers\VersionsRelationManager;
use App\Filament\Resources\DistributionPolicies\Schemas\DistributionPolicyForm;
use App\Filament\Resources\DistributionPolicies\Tables\DistributionPoliciesTable;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Services\Distribution\DistributionSimulator;
use App\Services\Distribution\PolicyResolver;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use UnitEnum;

/**
 * Who works each lead: rules the organization edits, versioned on every
 * change, and previewed against the LMS's current employees.
 */
class DistributionPolicyResource extends Resource
{
    protected static ?string $model = DistributionPolicy::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsPointingOut;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Distribution policies';

    protected static ?string $modelLabel = 'distribution policy';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return DistributionPolicyForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DistributionPoliciesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            VersionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDistributionPolicies::route('/'),
            'create' => CreateDistributionPolicy::route('/create'),
            'edit' => EditDistributionPolicy::route('/{record}/edit'),
            'replay' => ReplayDistributionPolicy::route('/{record}/replay'),
        ];
    }

    /**
     * Warns that other active policies of the same priority can take the
     * same leads, and names the one applied (the oldest). Null when the
     * policy overlaps none.
     */
    public static function overlapWarning(DistributionPolicy $policy): ?Notification
    {
        $overlapping = app(PolicyResolver::class)->overlapping($policy);

        if ($overlapping->isEmpty()) {
            return null;
        }

        $oldest = $overlapping->concat([$policy])->sortBy(fn (DistributionPolicy $candidate): int => (int) $candidate->getKey())->first();
        $applied = $oldest->is($policy) ? 'this one' : '"'.$oldest->name.'"';
        $names = $overlapping->map(fn (DistributionPolicy $other): string => '"'.$other->name.'"')->join(', ', ' and ');

        return Notification::make()
            ->title($overlapping->count() === 1 ? 'Overlaps with another policy' : "Overlaps with {$overlapping->count()} other policies")
            ->body("{$names} can take the same leads at the same priority ({$policy->priority}). When policies of equal priority both match a lead, the older one is applied: {$applied}. Give one of them a different priority to decide which comes first.")
            ->warning()
            ->persistent();
    }

    /**
     * Previews the saved version on the latest lead it would apply to (or
     * the latest lead), asking the LMS only for its eligible employees.
     */
    public static function simulateAction(): Action
    {
        return Action::make('simulate')
            ->label('Simulate')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->authorize('update')
            ->modalHeading(fn (DistributionPolicy $record): string => 'Simulate '.$record->name.' v'.$record->current_version)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn (DistributionPolicy $record): View => view('filament.resources.distribution-policies.simulation', self::simulation($record)));
    }

    /**
     * Opens the replay of the saved version over past leads.
     */
    public static function replayAction(): Action
    {
        return Action::make('replay')
            ->label('Replay')
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->authorize('update')
            ->url(fn (DistributionPolicy $record): string => self::getUrl('replay', ['record' => $record]));
    }

    /**
     * @return array{lead: ?Lead, simulation: ?array<string, mixed>}
     */
    public static function simulation(DistributionPolicy $policy): array
    {
        $version = $policy->currentVersion;
        $resolver = app(PolicyResolver::class);

        if ($version === null) {
            return ['lead' => null, 'simulation' => null];
        }

        $recent = Lead::query()->with(['source', 'product', 'workspace'])->latest('id')->limit(50)->get();
        $lead = $recent->first(fn (Lead $lead): bool => $resolver->matches((array) $version->conditions, $lead, now())) ?? $recent->first();

        return [
            'lead' => $lead,
            'simulation' => $lead === null ? null : app(DistributionSimulator::class)->simulate($version, $lead),
        ];
    }
}
