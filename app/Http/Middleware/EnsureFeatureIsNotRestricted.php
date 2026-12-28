<?php

namespace App\Http\Middleware;

use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Exceptions\FeatureRestricted;
use App\Domain\Restriction\FeatureRestrictions;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `restricted:{feature}`: refuses a route of a feature staff have restricted
 * for this account (D137), on the web and in the mobile app alike.
 *
 * A guard on the route, because a locked page or a disabled button protects
 * nothing: the address still works, and the person it is aimed at is the one
 * most likely to try it. Asked again inside the Actions reached from more
 * than one place. Platform staff, who have no account, pass.
 */
class EnsureFeatureIsNotRestricted
{
    public function __construct(
        protected FeatureRestrictions $restrictions,
    ) {}

    /**
     * `$page` names the screen a page address shows. Restricted, that screen
     * is drawn as it always is, heading and menu included, but holding only
     * the locked state: none of its own data is read or sent, so nothing of
     * it shows even for a moment. Any other request is refused, a request for
     * that screen's data as JSON (a popup's, D141) included.
     */
    public function handle(Request $request, Closure $next, string $feature, ?string $page = null): Response
    {
        $restricted = RestrictedFeature::tryFrom($feature)
            ?? throw new InvalidArgumentException("[{$feature}] is not a restrictable feature, so it cannot guard a route.");

        $subject = FeatureRestrictions::subjectOf($request->user('supplier') ?? $request->user());
        $row = $subject === null ? null : $this->restrictions->inForce($subject)->get($restricted->value);

        if ($row === null) {
            return $next($request);
        }

        $wantsData = $request->is('api/*') || ($request->wantsJson() && ! $request->inertia());

        if ($page !== null && $request->isMethod('GET') && ! $wantsData) {
            return Inertia::render($page, [
                'restricted' => [
                    'feature' => $restricted->value,
                    'ends_at' => $row->ends_at?->toIso8601String(),
                ],
            ])->toResponse($request);
        }

        throw new FeatureRestricted($restricted, $row->ends_at);
    }
}
