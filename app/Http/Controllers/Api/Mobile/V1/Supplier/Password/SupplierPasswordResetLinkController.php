<?php

namespace App\Http\Controllers\Api\Mobile\V1\Supplier\Password;

use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Requests\Mobile\Supplier\Password\SupplierForgotPasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

/**
 * Requesting a Supplier password reset link, against the `suppliers` broker
 * only (D25) — a client's email never receives a supplier reset.
 */
class SupplierPasswordResetLinkController extends MobileController
{
    /**
     * Email a password reset link
     *
     * Sends a reset link to a supplier email address. The link carries the
     * token the app then sends to `POST /supplier/reset-password`. The answer is
     * the same whether or not the address belongs to a supplier, as on the web
     * form, so it can never say who has an account.
     *
     * @unauthenticated
     *
     * @response array{message: string}
     */
    public function store(SupplierForgotPasswordRequest $request): JsonResponse
    {
        Password::broker('suppliers')->sendResetLink($request->safe()->only('email'));

        return new JsonResponse(['message' => __(Password::RESET_LINK_SENT)]);
    }
}
