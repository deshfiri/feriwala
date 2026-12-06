<?php

namespace App\Domain\SupportTicket\Exceptions;

use RuntimeException;

/**
 * A support action the rules do not allow. `field` names the form field the
 * message belongs on; the message itself is already translated.
 */
class SupportTicketRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'ticket')
    {
        parent::__construct($message);
    }

    /**
     * @param  array<string, string|int|float>  $replace
     */
    public static function because(string $key, string $field = 'ticket', array $replace = []): self
    {
        return new self(__('support.errors.'.$key, $replace), $field);
    }
}
