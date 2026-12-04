<?php

namespace App\Integrations\Courier\Drivers;

use App\Domain\Courier\Enums\CourierProviderCode;

class PathaoCourierDriver extends ApiBookedCourierDriver
{
    public function code(): CourierProviderCode
    {
        return CourierProviderCode::Pathao;
    }
}
