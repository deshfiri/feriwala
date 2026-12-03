<?php

namespace App\Domain\Website\Tracking;

use App\Domain\Website\Models\Website;

/**
 * A website's tracking choices, with their defaults.
 *
 * - `cod_purchase_trigger`: when a cash-on-delivery order counts as a purchase
 *   (see {@see CodPurchaseTrigger}); confirmed by default.
 * - `consent_mode`: `granted` (tags run; Google consent mode is told consent
 *   was given) or `ask` (a banner asks first; nothing that stores or sends
 *   advertising data runs until the visitor agrees).
 * - `report_milestones`: whether every fulfilment step (processing, packed,
 *   in transit…) is sent to Google Analytics as `order_progress`. Off by
 *   default: dispatch, delivery, cancellation and returns are always sent.
 */
final class TrackingOptions
{
    public const CONSENT_MODES = ['granted', 'ask'];

    /**
     * @return array{cod_purchase_trigger: string, consent_mode: string, report_milestones: bool}
     */
    public static function for(Website $website): array
    {
        $options = is_array($website->tracking_options) ? $website->tracking_options : [];
        $trigger = CodPurchaseTrigger::tryFrom((string) ($options['cod_purchase_trigger'] ?? '')) ?? CodPurchaseTrigger::default();
        $consent = in_array($options['consent_mode'] ?? null, self::CONSENT_MODES, true) ? $options['consent_mode'] : 'granted';

        return [
            'cod_purchase_trigger' => $trigger->value,
            'consent_mode' => $consent,
            'report_milestones' => (bool) ($options['report_milestones'] ?? false),
        ];
    }
}
