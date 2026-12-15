<?php

namespace App\Filament\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/**
 * Runs a service call from a panel page or action. When a business rule
 * refuses it (plan limit, owner protection, seat limit, a file held back
 * by its malware scan), the reason is shown as a notification and the
 * action stops without saving.
 */
class DomainRules
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     *
     * @throws Halt
     */
    public static function attempt(Closure $operation, string $title = 'Not saved'): mixed
    {
        try {
            return $operation();
        } catch (ValidationException $exception) {
            Notification::make()
                ->title($title)
                ->body(collect($exception->errors())->flatten()->first() ?? $exception->getMessage())
                ->danger()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }
}
