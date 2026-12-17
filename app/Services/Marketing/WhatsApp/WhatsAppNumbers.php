<?php

namespace App\Services\Marketing\WhatsApp;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Models\Workspace;
use App\Services\Monitoring\AlertManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Connecting a client's WhatsApp number: the provider is asked about the
 * number with the token given, and the number is saved only when it
 * answers, so a wrong ID or token is refused at once. A client sends from
 * one active number. Each check keeps what the provider reported and
 * raises an alert when the number cannot be read, is not connected, or
 * its quality rating is low (Meta then limits what it may send).
 */
class WhatsAppNumbers
{
    public function __construct(private Container $container, private AlertManager $alerts) {}

    /**
     * @throws ValidationException
     */
    public function connect(int $workspaceId, string $phoneNumberId, string $businessAccountId, string $accessToken, User $actor): WhatsAppNumber
    {
        $phoneNumberId = trim($phoneNumberId);
        $businessAccountId = trim($businessAccountId);
        $accessToken = trim($accessToken);

        $problems = array_filter([
            'phone_number_id' => preg_match('/^\d{5,30}$/', $phoneNumberId) !== 1 ? 'The phone number ID is the number WhatsApp Manager shows under the phone number (digits only), not the phone number itself.' : null,
            'business_account_id' => preg_match('/^\d{5,30}$/', $businessAccountId) !== 1 ? 'The WhatsApp Business Account ID is digits only, from WhatsApp Manager.' : null,
            'access_token' => $accessToken === '' || mb_strlen($accessToken) > 2000 || preg_match('/\s/', $accessToken) === 1 ? 'Paste the access token of a system user that may send messages for this number.' : null,
        ]);

        if (! Workspace::query()->whereKey($workspaceId)->exists()) {
            $problems['workspace_id'] = 'Choose one of your clients.';
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        if (WhatsAppNumber::query()->withoutGlobalScopes()->where('phone_number_id', $phoneNumberId)->exists()) {
            throw ValidationException::withMessages(['phone_number_id' => 'This phone number ID is already connected.']);
        }

        $this->ensureOnlyActive($workspaceId, null);

        $number = new WhatsAppNumber([
            'workspace_id' => $workspaceId,
            'phone_number_id' => $phoneNumberId,
            'business_account_id' => $businessAccountId,
            'access_token' => $accessToken,
            'is_active' => true,
            'created_by_user_id' => $actor->getKey(),
        ]);

        $report = $this->gateway()->check($number);

        if (is_string($report)) {
            throw ValidationException::withMessages(['access_token' => 'WhatsApp did not accept this number and token: '.$report]);
        }

        try {
            $number->fill([...$report, 'checked_at' => now(), 'last_error' => null])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone_number_id' => 'This phone number ID is already connected.']);
        }

        $this->raiseOrResolve($number);

        return $number;
    }

    /**
     * Ask the provider about the number again and keep its answer.
     */
    public function check(WhatsAppNumber $number): WhatsAppNumber
    {
        $report = $this->gateway()->check($number);

        $number->forceFill(is_string($report)
            ? ['checked_at' => now(), 'last_error' => mb_substr($report, 0, 500)]
            : [...$report, 'checked_at' => now(), 'last_error' => null])->save();

        $this->raiseOrResolve($number);

        return $number;
    }

    /**
     * A new access token for the number, kept only when it works.
     *
     * @throws ValidationException
     */
    public function replaceToken(WhatsAppNumber $number, string $accessToken, User $actor): WhatsAppNumber
    {
        $accessToken = trim($accessToken);

        if ($accessToken === '' || mb_strlen($accessToken) > 2000 || preg_match('/\s/', $accessToken) === 1) {
            throw ValidationException::withMessages(['access_token' => 'Paste the access token of a system user that may send messages for this number.']);
        }

        $trial = $number->replicate()->fill(['access_token' => $accessToken]);
        $report = $this->gateway()->check($trial);

        if (is_string($report)) {
            throw ValidationException::withMessages(['access_token' => 'WhatsApp did not accept this token: '.$report]);
        }

        $number->fill([...$report, 'access_token' => $accessToken, 'checked_at' => now(), 'last_error' => null])->save();
        $this->alerts->resolve('whatsapp.token_invalid.'.$number->getKey(), 'A new access token was connected by '.$actor->name.'.');
        $this->raiseOrResolve($number);

        return $number;
    }

    /**
     * @throws ValidationException
     */
    public function setActive(WhatsAppNumber $number, bool $active): void
    {
        if ($active) {
            $this->ensureOnlyActive($number->workspace_id, $number->getKey());
        }

        $number->forceFill(['is_active' => $active])->save();

        if (! $active) {
            foreach (['whatsapp.number_check.', 'whatsapp.status.', 'whatsapp.quality.', 'whatsapp.token_invalid.'] as $key) {
                $this->alerts->resolve($key.$number->getKey(), 'The number was switched off.');
            }
        }
    }

    public function isAvailable(): bool
    {
        return $this->container->bound(WhatsAppGateway::class) && $this->gateway()->isConfigured();
    }

    /**
     * @throws ValidationException
     */
    private function ensureOnlyActive(int $workspaceId, ?int $exceptId): void
    {
        $active = WhatsAppNumber::query()
            ->where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->first();

        if ($active !== null) {
            throw ValidationException::withMessages(['workspace_id' => 'The client already sends from '.$active->label().'. Switch that number off first.']);
        }
    }

    private function raiseOrResolve(WhatsAppNumber $number): void
    {
        $label = $number->label();
        $checks = [
            'whatsapp.number_check.' => $number->last_error === null ? null : [AlertSeverity::Warning, "WhatsApp number {$label} could not be checked", $number->last_error],
            'whatsapp.status.' => $number->connection_status === null || strtoupper($number->connection_status) === 'CONNECTED' ? null : [AlertSeverity::Warning, "WhatsApp number {$label} is not connected", "Meta reports its status as {$number->connection_status}; messages from it may be refused."],
            'whatsapp.quality.' => strtoupper((string) $number->quality_rating) !== 'RED' ? null : [AlertSeverity::Warning, "WhatsApp number {$label} has a low quality rating", 'Meta rates the messages from this number poorly (red) and may limit how many it can send. Review what is being sent and who to.'],
        ];

        foreach ($checks as $key => $alert) {
            if ($alert === null) {
                $this->alerts->resolve($key.$number->getKey());

                continue;
            }

            $this->alerts->raise($key.$number->getKey(), $alert[0], $alert[1], $alert[2], Integration::Meta);
        }
    }

    private function gateway(): WhatsAppGateway
    {
        if (! $this->container->bound(WhatsAppGateway::class)) {
            throw ValidationException::withMessages(['phone_number_id' => 'No WhatsApp gateway is configured (FLI_WHATSAPP_GATEWAY).']);
        }

        return $this->container->make(WhatsAppGateway::class);
    }
}
