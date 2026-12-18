<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\MetaPageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['workspace_id', 'meta_connection_id', 'page_id', 'name', 'page_access_token', 'instagram_account_id', 'instagram_username', 'is_active', 'subscribed_at', 'last_lead_at'])]
#[Hidden(['page_access_token'])]
class MetaPage extends Model
{
    /** @use HasFactory<MetaPageFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_access_token' => 'encrypted',
            'is_active' => 'boolean',
            'subscribed_at' => 'datetime',
            'last_lead_at' => 'datetime',
        ];
    }

    /**
     * The token used for Graph calls about this Page: its own Page token when
     * one is stored, otherwise the connection's token.
     */
    public function graphToken(): ?string
    {
        // Inside the model `$this->connection` is the database connection's
        // name, so the relation is read by name.
        return $this->page_access_token ?: $this->getRelationValue('connection')?->access_token;
    }

    /**
     * @return BelongsTo<MetaConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(MetaConnection::class, 'meta_connection_id');
    }

    /**
     * @return HasMany<MetaLeadForm, $this>
     */
    public function forms(): HasMany
    {
        return $this->hasMany(MetaLeadForm::class);
    }
}
