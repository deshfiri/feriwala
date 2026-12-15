<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Support\Security\SignInPortal;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * A new password, then the page it works on: staff reset theirs through the
 * same link a Partner does, and would be refused at the Partner page. Only
 * someone who held a valid reset link gets this far, so naming the page tells
 * them nothing new.
 */
class PasswordResetResponse implements PasswordResetResponseContract
{
    public function __construct(
        protected string $status,
    ) {}

    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['message' => trans($this->status)], 200);
        }

        $user = User::query()->where('email', mb_strtolower((string) $request->input('email')))->first();
        $portal = $user === null ? SignInPortal::Partner : SignInPortal::for($user);

        return redirect()->route($portal->loginRoute())->with('status', trans($this->status));
    }
}
