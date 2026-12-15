<?php

namespace App\Domain\Supplier\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passkeys\Passkey;

/**
 * A passkey a Vendor signs in with (D69): the package's model on a table of its
 * own, so looking for a Partner's passkey never finds a Vendor's.
 *
 * @property int $supplier_id
 * @property-read Supplier $user
 */
class SupplierPasskey extends Passkey
{
    protected $table = 'supplier_passkeys';

    /**
     * The package calls whoever a passkey belongs to its user.
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = Supplier::class;

        return $this->belongsTo($model, 'supplier_id');
    }
}
