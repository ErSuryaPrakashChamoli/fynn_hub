<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The steps visitors should take, in order. `steps`: [{label, event, value}],
 * where `value` is the page path (a trailing * makes it a prefix), the
 * call-to-action label or the form key, and may be empty.
 */
#[Fillable(['organization_id', 'website_id', 'name', 'steps'])]
class WebsiteFunnel extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}
