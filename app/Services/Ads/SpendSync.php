<?php

namespace App\Services\Ads;

use App\Models\AdAccount;
use Carbon\CarbonImmutable;

/**
 * Reads an ad account's daily figures per ad from its platform's API and
 * stores them through `AdSpendWriter`, replacing the campaign days read. A
 * failure keeps what was stored, is kept on the account and raises an
 * alert under `AdAccount::syncAlertKey()`.
 */
interface SpendSync
{
    /**
     * @return int|null campaign days stored, or null when the sync failed
     */
    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int;
}
