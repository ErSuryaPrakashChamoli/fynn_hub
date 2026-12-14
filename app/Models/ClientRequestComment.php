<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message on a client request. Internal notes are for the agency only.
 */
#[Fillable(['organization_id', 'client_request_id', 'user_id', 'body', 'is_internal'])]
class ClientRequestComment extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToClient(Builder $query): void
    {
        $query->where('is_internal', false);
    }

    /**
     * @return BelongsTo<ClientRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ClientRequest::class, 'client_request_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
