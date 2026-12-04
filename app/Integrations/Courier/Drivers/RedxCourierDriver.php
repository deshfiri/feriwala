<?php

namespace App\Integrations\Courier\Drivers;

use App\Domain\Courier\Enums\CourierProviderCode;

class RedxCourierDriver extends ApiBookedCourierDriver
{
    public function code(): CourierProviderCode
    {
        return CourierProviderCode::Redx;
    }
}
