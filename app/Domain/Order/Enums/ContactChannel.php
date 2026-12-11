<?php

namespace App\Domain\Order\Enums;

/**
 * How staff were in touch with an order's customer (D59).
 */
enum ContactChannel: string
{
    case Call = 'call';
    case Sms = 'sms';
    case Whatsapp = 'whatsapp';
    case Email = 'email';
    case Other = 'other';
}
