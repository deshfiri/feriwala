<?php

namespace App\Http\Controllers\Supplier\Auth;

use App\Domain\Supplier\Actions\StoreSupplierPasskey;
use App\Domain\Supplier\Actions\VerifySupplierPasskey;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireSupplierPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Contracts\PasskeyDeletedResponse;
use Laravel\Passkeys\Contracts\PasskeyRegistrationResponse;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Support\WebAuthn;

/**
 * A Vendor's passkeys (D69): signing in with one, confirming it is them with
 * one, and the list on their Security page. Each step is the package's own, as
 * Partners and staff use it; only whose passkeys they are differs.
 */
class SupplierPasskeyController extends Controller
{
    public function login(PasskeyVerificationRequest $request, VerifySupplierPasskey $verify): JsonResponse
    {
        /** @var Supplier $supplier */
        $supplier = $verify($request->credential(), $request->verificationOptions())->user;

        // As with the right password, a deactivated account is refused.
        if ($supplier->status === SupplierStatus::Closed) {
            throw InvalidPasskeyException::make(__('supplier.auth.deactivated'));
        }

        Auth::guard('supplier')->login($supplier, $request->remember());

        $request->session()->regenerate();

        RequireSupplierPassword::confirm($request, $supplier);

        return new JsonResponse(['redirect' => AuthenticatedSupplierSessionController::landing($request)]);
    }

    public function confirmOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $options = $generate($this->supplier($request));

        $request->session()->put('passkey.verification_options', WebAuthn::toJson($options));

        return new JsonResponse(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function confirm(PasskeyVerificationRequest $request, VerifySupplierPasskey $verify): JsonResponse
    {
        $supplier = $this->supplier($request);

        $verify($request->credential(), $request->verificationOptions(), $supplier);

        RequireSupplierPassword::confirm($request, $supplier);

        return new JsonResponse(['redirect' => redirect()->intended(route('supplier.security.edit'))->getTargetUrl()]);
    }

    public function registrationOptions(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $options = $generate($this->supplier($request));

        $request->session()->put('passkey.registration_options', WebAuthn::toJson($options));

        return new JsonResponse(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function store(PasskeyRegistrationRequest $request, StoreSupplierPasskey $store): PasskeyRegistrationResponse
    {
        $passkey = $store(
            $this->supplier($request),
            $request->string('name')->toString(),
            $request->credential(),
            $request->registrationOptions(),
        );

        return app(PasskeyRegistrationResponse::class)->withPasskey($passkey);
    }

    public function destroy(Request $request, int $id, DeletePasskey $delete): PasskeyDeletedResponse
    {
        $supplier = $this->supplier($request);

        // Found among their own, so another Vendor's is not there to find.
        $delete($supplier, $supplier->passkeys()->findOrFail($id));

        return app(PasskeyDeletedResponse::class);
    }

    private function supplier(Request $request): Supplier
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return $supplier;
    }
}
