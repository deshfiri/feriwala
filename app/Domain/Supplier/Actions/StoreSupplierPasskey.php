<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Supplier\Models\SupplierPasskey;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\CredentialRecord;

/**
 * The package's own registration of a passkey, unique among Vendors' passkeys.
 */
class StoreSupplierPasskey extends StorePasskey
{
    protected function ensureCredentialIsUnique(CredentialRecord $source): void
    {
        $taken = SupplierPasskey::query()
            ->where('credential_id', Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId))
            ->exists();

        if ($taken) {
            throw InvalidPasskeyException::make('Unable to register this passkey.');
        }
    }
}
