<?php

namespace App\Domain\Account\ContactVerification;

/**
 * How an email address or mobile number came to be verified. A staff
 * verification is always told apart from a code the person typed.
 */
enum ContactMethod: string
{
    case MobileOtp = 'mobile_otp';
    case EmailOtp = 'email_otp';
    case EmailLink = 'email_link';
    case Manual = 'manual';

    public function label(): string
    {
        return __('contact_verification.methods.'.$this->value);
    }
}
