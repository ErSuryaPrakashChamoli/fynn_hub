<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\ClientReportStatus;
use Database\Factories\ClientReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A client's (or brand's) report for one month: the figures FynnHub
 * recorded, frozen when prepared (and refreshed only while a draft), and
 * the team's written summary. Client users see it once published.
 *
 * @property array{modules: array<string, bool>, current: array<string, mixed>, previous: array<string, mixed>} $figures
 */
#[Fillable([
    'organization_id', 'workspace_id', 'month', 'status', 'figures', 'summary', 'figures_at',
    'prepared_by_user_id', 'published_by_user_id', 'published_at',
])]
class ClientReport extends Model
{
    /** @use HasFactory<ClientReportFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'status' => ClientReportStatus::class,
            'figures' => 'array',
            'figures_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function isPublished(): bool
    {
        return $this->status === ClientReportStatus::Published;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }
}
