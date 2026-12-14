<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use Database\Factories\InboundMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The inbox: every request, webhook and event FynnHub receives, recorded
 * before it is acknowledged. The body is encrypted and pruned after the
 * retention period; the stored reply makes idempotent replays possible.
 */
#[Fillable(['organization_id',
    'channel', 'api_client_id', 'lead_source_id', 'idempotency_key', 'external_id', 'event', 'request_hash',
    'method', 'path', 'ip_address', 'headers', 'body', 'body_pruned_at', 'signature_valid', 'status',
    'status_reason', 'attempts', 'response_status', 'response_body', 'lead_id', 'received_at', 'processed_at',
    'available_at',
])]
#[Hidden(['body'])]
class InboundMessage extends Model
{
    /** @use HasFactory<InboundMessageFactory> */
    use BelongsToOrganization, HasFactory, HasUlids;

    public function organizationIsOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => InboundChannel::class,
            'status' => InboundStatus::class,
            'headers' => 'array',
            'body' => 'encrypted',
            'body_pruned_at' => 'datetime',
            'signature_valid' => 'boolean',
            'attempts' => 'integer',
            'response_body' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'available_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodedBody(): ?array
    {
        if ($this->body === null) {
            return null;
        }

        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return BelongsTo<ApiClient, $this>
     */
    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
