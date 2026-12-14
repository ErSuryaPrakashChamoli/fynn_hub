<?php

namespace App\Models;

use App\Enums\Integration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Metadata of one outbound HTTP call (never bodies or credentials), used for
 * response-time and failure-rate monitoring.
 */
#[Fillable(['integration', 'operation', 'method', 'url', 'status_code', 'duration_ms', 'successful', 'error'])]
class HttpCallLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'integration' => Integration::class,
            'successful' => 'boolean',
            'status_code' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
