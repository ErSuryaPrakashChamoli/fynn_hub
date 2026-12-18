<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Enums\AssignmentStatus;
use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\Lead;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->weight('medium')
                    ->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::search($query, $search)),
                TextColumn::make('customer_name')->label('Customer')->placeholder('-')->limit(30),
                TextColumn::make('masked_mobile')
                    ->label('Mobile')
                    ->state(fn (Lead $record): ?string => $record->contact?->maskedMobile())
                    ->placeholder('-'),
                TextColumn::make('source.name')->label('Source')->toggleable(),
                TextColumn::make('product.name')
                    ->label('Product')
                    ->state(fn (Lead $record): ?string => $record->product?->name ?? $record->product_name)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('requested_amount')->label('Amount')->money(TenantContext::currency())->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('distribution_status')->label('Distribution')->badge(),
                TextColumn::make('assignment_status')->label('Assignment')->badge()->placeholder('-')->toggleable(),
                TextColumn::make('lms_milestone')->label('LMS milestone')->badge()->placeholder('-'),
                TextColumn::make('lms_outcome')->label('Outcome')->badge()->placeholder('-')->toggleable(),
                TextColumn::make('quality_score')->label('Quality')->numeric()->sortable()->placeholder('-')->toggleable(),
                TextColumn::make('review_status')->label('Review')->badge()->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('submissions_count')->label('Submissions')->numeric()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('received_at')->label('Received')->dateTime('d M Y, H:i')->sortable(),
            ])
            ->defaultSort('received_at', 'desc')
            ->searchPlaceholder('Reference, ID, name, mobile or email')
            ->splitSearchTerms(false)
            ->filters([
                SelectFilter::make('lead_source_id')->label('Source')->relationship('source', 'name')->preload(),
                SelectFilter::make('loan_product_id')->label('Product')->relationship('product', 'name')->preload(),
                SelectFilter::make('distribution_status')->options(DistributionStatus::class)->multiple(),
                SelectFilter::make('assignment_status')->label('Assignment')->options(AssignmentStatus::class)->multiple(),
                SelectFilter::make('lms_milestone')->label('LMS milestone')->options(LmsMilestone::class)->multiple(),
                SelectFilter::make('lms_outcome')->label('Outcome')->options(LmsOutcome::class)->multiple(),
                SelectFilter::make('review_status')->label('Review')->options(ReviewStatus::class)->multiple(),
                SelectFilter::make('quality_band')
                    ->label('Quality')
                    ->options(['high' => 'High (70–100)', 'medium' => 'Medium (40–69)', 'low' => 'Low (0–39)'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'high' => $query->where('quality_score', '>=', 70),
                        'medium' => $query->whereBetween('quality_score', [40, 69]),
                        'low' => $query->where('quality_score', '<', 40),
                        default => $query,
                    }),
                TernaryFilter::make('repeat')
                    ->label('Repeat submissions')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('submissions_count', '>', 1),
                        false: fn (Builder $query): Builder => $query->where('submissions_count', 1),
                    ),
                Filter::make('received_at')
                    ->schema([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('received_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where('received_at', '<', now()->parse($date)->addDay()))),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Matches FynnHub, website, Meta and LMS identifiers and the customer
     * name. A mobile number or email is matched exactly through its blind
     * index, since the stored values are encrypted.
     */
    public static function search(Builder $query, string $search): Builder
    {
        $search = trim($search);
        $blindIndex = app(BlindIndex::class);
        $mobileHash = $blindIndex->mobile(PhoneNumber::normalise($search));
        $emailHash = str_contains($search, '@') ? $blindIndex->email($search) : null;

        return $query->where(function (Builder $query) use ($search, $mobileHash, $emailHash): void {
            $query->where('reference', 'like', $search.'%')
                ->orWhere('central_lead_id', strtolower($search))
                ->orWhere('website_lead_id', $search)
                ->orWhere('meta_lead_id', $search)
                ->orWhere('external_source_id', $search)
                ->orWhere('lms_record_id', $search)
                ->orWhere('customer_name', 'like', '%'.$search.'%');

            if ($mobileHash !== null) {
                $query->orWhereHas('contact', fn (Builder $contact): Builder => $contact->where('mobile_hash', $mobileHash));
            }

            if ($emailHash !== null) {
                $query->orWhereHas('contact', fn (Builder $contact): Builder => $contact->where('email_hash', $emailHash));
            }
        });
    }
}
