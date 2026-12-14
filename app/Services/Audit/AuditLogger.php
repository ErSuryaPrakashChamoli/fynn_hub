<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Writes the audit trail. Values of sensitive attributes (secrets, tokens,
 * passwords, a model's hidden attributes) are never stored.
 */
class AuditLogger
{
    /**
     * Attribute names whose values are always redacted.
     */
    private const string SensitivePattern = '/(secret|token|password|key_hash|recovery_codes|mobile|email_hash|payload|body)/i';

    /**
     * Attributes whose changes are bookkeeping, not worth an audit entry.
     *
     * @var list<string>
     */
    private const array Ignored = ['updated_at', 'created_at', 'last_login_at', 'last_login_ip', 'remember_token', 'last_used_at', 'last_used_ip', 'last_lead_at', 'last_checked_at', 'last_synced_at'];

    /**
     * @param  array<string, mixed>  $properties
     */
    public function log(string $action, string $description, ?Model $subject = null, array $properties = [], ?User $user = null): AuditLog
    {
        $user ??= Auth::user() instanceof User ? Auth::user() : null;
        $request = app()->runningInConsole() ? null : request();

        return AuditLog::query()->create([
            'organization_id' => $this->organizationFor($subject, $properties),
            'user_id' => $user?->getKey(),
            'actor_type' => $user !== null ? 'user' : 'system',
            'actor_label' => $user?->email ?? (app()->runningInConsole() ? 'console' : 'system'),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'description' => Str::limit($description, 490),
            'properties' => $properties === [] ? null : $properties,
            'ip_address' => $request?->ip(),
            'user_agent' => $request === null ? null : Str::limit((string) $request->userAgent(), 490, ''),
            'created_at' => now(),
        ]);
    }

    /**
     * Record a created, updated or deleted model event.
     */
    public function modelEvent(string $event, Model $model): void
    {
        $changes = match ($event) {
            'updated' => $this->changes($model),
            'created' => ['attributes' => $this->redact($model, array_diff_key($model->getAttributes(), array_flip(self::Ignored)))],
            default => [],
        };

        if ($event === 'updated' && $changes === []) {
            return;
        }

        $type = Str::of(class_basename($model))->snake()->toString();
        $label = $model->getAttribute('name') ?? $model->getAttribute('code') ?? '#'.$model->getKey();

        $this->log(
            "{$type}.{$event}",
            Str::of(class_basename($model))->headline()->append(" \"{$label}\" {$event}")->toString(),
            $model,
            $event === 'updated' ? ['changes' => $changes] : $changes,
        );
    }

    /**
     * The organization an entry belongs to: the current tenant, else the
     * subject's own organization (so work done outside a tenant, such as
     * accepting an invitation, still lands in that organization's trail).
     *
     * @param  array<string, mixed>  $properties
     */
    private function organizationFor(?Model $subject, array $properties): ?int
    {
        if (TenantContext::id() !== null) {
            return TenantContext::id();
        }

        $owner = $subject instanceof Organization ? $subject->getKey() : $subject?->getAttribute('organization_id');
        $owner ??= $properties['organization_id'] ?? null;

        return is_numeric($owner) ? (int) $owner : null;
    }

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function changes(Model $model): array
    {
        $changes = [];

        foreach (array_diff_key($model->getChanges(), array_flip(self::Ignored)) as $attribute => $new) {
            $changes[$attribute] = [
                'old' => $this->redactValue($model, $attribute, $model->getOriginal($attribute)),
                'new' => $this->redactValue($model, $attribute, $model->getAttribute($attribute)),
            ];
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function redact(Model $model, array $attributes): array
    {
        foreach ($attributes as $attribute => $value) {
            $attributes[$attribute] = $this->redactValue($model, $attribute, $model->getAttribute($attribute));
        }

        return $attributes;
    }

    private function redactValue(Model $model, string $attribute, mixed $value): mixed
    {
        if (in_array($attribute, $model->getHidden(), true) || preg_match(self::SensitivePattern, $attribute) === 1) {
            return $value === null ? null : '[redacted]';
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return $value;
    }
}
