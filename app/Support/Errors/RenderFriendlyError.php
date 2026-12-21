<?php

namespace App\Support\Errors;

use App\Support\Security\ConfirmInPlace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What a failed request answers with, instead of a bare error page:
 *
 *   - From a Banij screen (an Inertia request): the explanation as JSON, which
 *     the screen shows in its error pop-up over the page the person was on
 *     (resources/js/components/errors/error-dialog-host.tsx).
 *   - Opened directly in the browser: a full Banij error page with the same
 *     explanation and ways out (resources/views/errors/banij.blade.php).
 *   - API and JSON callers keep their JSON, with the reference as a header.
 *
 * Left alone: redirects and validation (the form shows those beside its
 * fields), being asked for a password or passkey ({@see ConfirmInPlace}), the
 * maintenance page, and — when debugging locally — a server error's own debug
 * page.
 */
class RenderFriendlyError
{
    public function __construct(
        protected ErrorPresenter $presenter,
        protected ErrorReference $reference,
    ) {}

    public function handle(Response $response, Throwable $exception, Request $request): Response
    {
        $status = $response->getStatusCode();

        if ($status < 400 || ConfirmInPlace::isAsking($response)) {
            return $response;
        }

        if ($request->is('api/*') || ($request->expectsJson() && ! $request->hasHeader('X-Inertia'))) {
            if ($status >= 500 && $this->reference->issued() !== null) {
                $response->headers->set('X-Error-Reference', $this->reference->issued());
            }

            return $response;
        }

        if ($status === 503 && app()->isDownForMaintenance()) {
            return $response;
        }

        if ($status >= 500 && config('app.debug') && ! config('app.friendly_errors_in_debug', false)) {
            return $response;
        }

        $error = $this->presenter->present($exception, $status, $request);

        // A business rule that refused (not enough balance, KYC missing, …) is
        // the person's to fix, not a server fault: answer it as such.
        if ($status >= 500 && ! ErrorKind::from($error['kind'])->isTechnical()) {
            $error['status'] = $status = 422;
        }

        if ($request->hasHeader('X-Inertia')) {
            $this->bringBackAfterSignIn($error['kind'], $request);

            return new JsonResponse(['banijError' => $error], $status, array_filter([
                'X-Error-Reference' => $error['reference'],
                'Vary' => 'X-Inertia',
            ]));
        }

        return response()->view('errors.banij', ['error' => $error], $status, array_filter([
            'X-Error-Reference' => $error['reference'],
        ]));
    }

    /**
     * Signed out while on a page: signing in again returns to that page, not to
     * the dashboard.
     */
    protected function bringBackAfterSignIn(string $kind, Request $request): void
    {
        if ($kind !== ErrorKind::SessionExpired->value || ! $request->hasSession()
            || $request->user() !== null || $request->user('supplier') !== null) {
            return;
        }

        $page = url()->previous();

        if (str_starts_with($page, $request->getSchemeAndHttpHost().'/')) {
            redirect()->setIntendedUrl($page);
        }
    }
}
