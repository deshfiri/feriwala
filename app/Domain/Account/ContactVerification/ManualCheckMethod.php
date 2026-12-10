<?php

namespace App\Domain\Account\ContactVerification;

/**
 * What staff did to satisfy themselves the contact is the person's, when they
 * verify it by hand instead of by code.
 */
enum ManualCheckMethod: string
{
    case PhoneCall = 'phone_call';
    case VideoCall = 'video_call';
    case InPerson = 'in_person';
    case DocumentCheck = 'document_check';
    case Other = 'other';

    public function label(): string
    {
        return __('contact_verification.check_methods.'.$this->value);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
