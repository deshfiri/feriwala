<?php

namespace App\Domain\Restriction\Exceptions;

use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Support\Errors\ErrorKind;
use App\Support\Errors\RestrictedAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A feature staff have restricted for this account (D137).
 *
 * On a page it is the usual error pop-up, with Contact Support. To the mobile
 * app it is `{code: feature_restricted, feature, ends_at, message}`, so the app
 * can draw its own locked state. Never the reason staff gave.
 */
class FeatureRestricted extends RestrictedAccess
{
    public function __construct(
        public readonly RestrictedFeature $feature,
        public readonly ?CarbonImmutable $endsAt,
    ) {
        parent::__construct(ErrorKind::FeatureRestricted, self::message($endsAt));
    }

    /** What the account is told: restricted, until when, and where to ask. */
    public static function message(?CarbonImmutable $endsAt): string
    {
        $message = __('restriction.locked.description');

        if ($endsAt === null) {
            return $message;
        }

        return $message.' '.__('restriction.locked.until', ['date' => self::when($endsAt)]);
    }

    /** A restriction's end as people read it, in Banij's time zone. */
    public static function when(CarbonImmutable $at): string
    {
        return $at->timezone((string) config('app.timezone'))->translatedFormat('j M Y, g:i A');
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        return new JsonResponse([
            'code' => 'feature_restricted',
            'feature' => $this->feature->value,
            'ends_at' => $this->endsAt?->toIso8601String(),
            'message' => $this->reason,
        ], 403);
    }
}
