<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ChargeFrequency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One priced item of a proposal. `amount` (quantity × unit price) is
 * worked out, never typed in. Once the proposal is accepted, a monthly
 * line points to the service agreement made from it and a one-time line
 * to the invoice line that bills it; deleting either frees the line to
 * be set up again.
 */
#[Fillable([
    'organization_id', 'proposal_id', 'position', 'service_id', 'description', 'frequency', 'quantity', 'unit_price', 'amount',
    'service_agreement_id', 'invoice_line_id',
])]
class ProposalLine extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'frequency' => ChargeFrequency::class,
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<ServiceAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ServiceAgreement::class, 'service_agreement_id');
    }
}
