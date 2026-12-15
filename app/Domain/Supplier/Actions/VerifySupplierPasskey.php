<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Supplier\Models\SupplierPasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\PublicKeyCredential;

/**
 * The package's own check of a passkey's signature, looking among Vendors'
 * passkeys only.
 */
class VerifySupplierPasskey extends VerifyPasskey
{
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        $query = SupplierPasskey::query()
            ->where('credential_id', Base64UrlSafe::encodeUnpadded($credential->rawId));

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? $this->notRecognized();
    }

    public function ensurePasskeyBelongsToUser(Passkey $passkey, ?PasskeyUser $user): void
    {
        if ($user !== null && $passkey->getAttribute('supplier_id') !== $user->getKey()) {
            $this->notRecognized();
        }
    }

    /**
     * The words the Partner's page uses.
     */
    private function notRecognized(): never
    {
        throw InvalidPasskeyException::make('Passkey not recognized. It may have been removed from your account.');
    }
}
