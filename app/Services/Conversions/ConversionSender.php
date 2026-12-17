<?php

namespace App\Services\Conversions;

/**
 * Reports one conversion to one platform and says what its answer means.
 */
interface ConversionSender
{
    public function send(ConversionEvent $event): ConversionAnswer;
}
