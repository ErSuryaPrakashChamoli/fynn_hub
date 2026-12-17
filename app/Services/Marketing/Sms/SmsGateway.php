<?php

namespace App\Services\Marketing\Sms;

use App\Services\Marketing\Drivers\DriverResult;

/**
 * A DLT-registered SMS provider. None is connected until the provider is
 * chosen (owner action O-10); its adapter implements this contract and is
 * named in `fynnhub.sms.gateway`.
 */
interface SmsGateway
{
    public function send(SmsRequest $request): DriverResult;
}
