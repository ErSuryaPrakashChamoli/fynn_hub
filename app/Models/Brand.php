<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\BrandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client's brand and how it must be presented: voice, colours, fonts
 * and rules. Guideline files are client documents linked to the brand.
 *
 * `colors` is a list of {name, hex}; `fonts` a list of font names.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'tagline', 'description', 'tone_of_voice', 'colors', 'fonts', 'guidelines'])]
class Brand extends Model
{
    /** @use HasFactory<BrandFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'colors' => 'array',
            'fonts' => 'array',
        ];
    }

    /**
     * @return HasMany<ClientDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    /**
     * @return HasMany<ClientAccount, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(ClientAccount::class);
    }
}
