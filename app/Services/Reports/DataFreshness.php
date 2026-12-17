<?php

namespace App\Services\Reports;

use App\Enums\DataSource;
use App\Enums\StatusHistoryKind;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Models\ClientRequest;
use App\Models\Deliverable;
use App\Models\DistributionDecision;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadStatusChange;
use App\Models\MarketingMessage;
use App\Models\OutboundDelivery;
use App\Models\Publication;
use App\Models\SeoProject;
use App\Models\TimeEntry;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * When each data source last received data, within what the current member
 * may see: the "as of" moment of the figures built on it.
 */
class DataFreshness
{
    /**
     * @var array<string, CarbonImmutable|null>
     */
    private array $resolved = [];

    public function latest(DataSource $source): ?CarbonImmutable
    {
        if (array_key_exists($source->value, $this->resolved)) {
            return $this->resolved[$source->value];
        }

        $latest = match ($source) {
            DataSource::Leads => Lead::query()->max('received_at'),
            DataSource::LmsDeliveries => $this->ofVisibleLeads(OutboundDelivery::query())->max('updated_at'),
            DataSource::LmsProgress => $this->ofVisibleLeads(LeadStatusChange::query()->where('kind', StatusHistoryKind::Lms))->max('occurred_at'),
            DataSource::AdSpend => collect([
                AdAccount::query()->max('last_synced_at'),
                AdSpendImport::query()->max('completed_at'),
            ])->filter()->max(),
            DataSource::MarketingMessages => MarketingMessage::query()->max('sent_at'),
            DataSource::Distribution => $this->ofVisibleLeads(DistributionDecision::query())->max('decided_at'),
            DataSource::ServiceDelivery => Deliverable::query()->max('updated_at'),
            DataSource::SocialPublishing => Publication::query()->max('published_at'),
            DataSource::ClientRequests => ClientRequest::query()->max('updated_at'),
            DataSource::Invoicing => Invoice::query()->max('issued_at'),
            DataSource::Timesheets => $this->ofVisibleWorkspaces(TimeEntry::query())->max('updated_at'),
            DataSource::Expenses => $this->ofVisibleWorkspaces(Expense::query())->max('updated_at'),
            DataSource::GoogleAnalytics => Website::query()->max('ga4_imported_at'),
            DataSource::SearchConsole => SeoProject::query()->max('search_console_imported_at'),
            DataSource::Website => Website::query()->pluck('id')
                ->map(fn (int $id): mixed => $this->latestWebsiteEvent($id))
                ->filter()
                ->max(),
        };

        return $this->resolved[$source->value] = $latest === null ? null : CarbonImmutable::parse($latest, 'UTC');
    }

    /**
     * The latest event of one of the tenant's websites (the id comes from the
     * scoped Website query). Leaving out the organization scope lets MySQL
     * read the maximum straight from the (website_id, occurred_at) index
     * instead of checking the organization of every event.
     */
    private function latestWebsiteEvent(int $websiteId): mixed
    {
        return WebsiteEvent::query()->withoutGlobalScopes()->where('website_id', $websiteId)->max('occurred_at');
    }

    /**
     * Each source with its "as of" moment in the organization's timezone.
     *
     * @param  list<DataSource>  $sources
     * @return list<array{source: DataSource, label: string, as_of: ?string}>
     */
    public function describe(array $sources): array
    {
        return array_map(fn (DataSource $source): array => [
            'source' => $source,
            'label' => $source->freshnessLabel(),
            'as_of' => $this->latest($source)?->setTimezone(TenantContext::timezone())->format('d M Y, H:i'),
        ], $sources);
    }

    /**
     * Rows of the clients the member can see; for a member who sees every
     * client, the organization's own rows too.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function ofVisibleWorkspaces(Builder $query): Builder
    {
        $visible = TenantContext::workspaceIds();

        return $visible === null ? $query : $query->whereIn('workspace_id', $visible);
    }

    /**
     * Records of an organization-wide table limited to the leads a member
     * restricted to some clients can see.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function ofVisibleLeads(Builder $query): Builder
    {
        return $query->when(TenantContext::workspaceIds() !== null, fn (Builder $query): Builder => $query->whereIn('lead_id', Lead::query()->select('id')));
    }
}
