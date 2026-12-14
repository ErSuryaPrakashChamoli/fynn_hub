<?php

namespace App\Concerns;

use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes an audit entry whenever the model is created, updated or deleted.
 * Used on configuration models (sources, products, API clients, users...).
 */
trait RecordsAuditTrail
{
    public static function bootRecordsAuditTrail(): void
    {
        static::created(fn (Model $model) => app(AuditLogger::class)->modelEvent('created', $model));
        static::updated(fn (Model $model) => app(AuditLogger::class)->modelEvent('updated', $model));
        static::deleted(fn (Model $model) => app(AuditLogger::class)->modelEvent('deleted', $model));
    }
}
