<?php

namespace App\Domain\PlatformFee\Events;

use App\Domain\PlatformFee\PlatformFeeRates;

/**
 * A Platform fee rate changed, and the change has committed (D140).
 *
 * Carries nothing: whatever listens reads the rates in force from
 * {@see PlatformFeeRates}, and must not mind being told twice.
 */
final readonly class PlatformFeeRatesChanged {}
