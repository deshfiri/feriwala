<?php

namespace App\Domain\Courier\Exceptions;

use App\Domain\Courier\Actions\EndCourierBooking;
use RuntimeException;

/**
 * The order's parcel is still with a courier, so what was asked for waits
 * ({@see EndCourierBooking}). The message is for the person who asked.
 */
class CourierHoldsParcel extends RuntimeException {}
