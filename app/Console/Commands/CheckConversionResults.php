<?php

namespace App\Console\Commands;

use App\Services\Conversions\GoogleAdsConversionResults;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:conversion-results')]
#[Description('Ask Google Ads whether it accepted the conversions it took, once it has had time to process them')]
class CheckConversionResults extends Command
{
    public function handle(GoogleAdsConversionResults $results): int
    {
        $counts = $results->checkDue();
        $this->components->info("{$counts['accepted']} accepted, {$counts['refused']} refused, {$counts['unknown']} not known, {$counts['waiting']} still awaited, {$counts['failed']} failure(s).");

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
