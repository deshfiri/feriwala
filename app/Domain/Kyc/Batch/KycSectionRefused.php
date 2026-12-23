<?php

namespace App\Domain\Kyc\Batch;

use RuntimeException;

/**
 * Why a section cannot be sent, approved or sent back (D110), in words for
 * the person who tried.
 */
final class KycSectionRefused extends RuntimeException
{
    public static function unknown(): self
    {
        return new self(__('kyc.section.refused.unknown'));
    }

    public static function locked(): self
    {
        return new self(__('kyc.section.refused.locked'));
    }

    public static function alreadySent(): self
    {
        return new self(__('kyc.section.refused.already_sent'));
    }

    /**
     * @param  list<string>  $missing
     */
    public static function incomplete(array $missing): self
    {
        return new self(__('kyc.section.refused.incomplete', ['items' => implode('; ', $missing)]));
    }

    public static function notWaiting(): self
    {
        return new self(__('kyc.section.refused.not_waiting'));
    }

    /**
     * @param  list<string>  $problems
     */
    public static function notReady(array $problems): self
    {
        return new self(__('kyc.section.refused.not_ready', ['items' => implode('; ', $problems)]));
    }

    public static function nothingRejected(): self
    {
        return new self(__('kyc.section.refused.nothing_rejected'));
    }
}
