<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff setting a Supplier's password (for example when it is handed over in
 * person), or only requiring a new one at the next sign-in.
 *
 * The password is hashed by the model and never recorded anywhere else; the
 * audit entry says a password was set, not what it was. Setting one, or
 * requiring one, signs the Supplier out of the app (its tokens are revoked);
 * setting one also drops any pending set-password link.
 */
class SetSupplierPasswordByStaff
{
    public function __construct(
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    public function handle(User $actor, Supplier $supplier, ?string $password, bool $mustChange, string $reason): void
    {
        $this->database->transaction(function () use ($actor, $supplier, $password, $mustChange, $reason) {
            $attributes = ['must_change_password' => $mustChange];
            $passkeys = 0;

            if ($password !== null) {
                $attributes['password'] = $password;
                $attributes['remember_token'] = Str::random(60);
            }

            $supplier->forceFill($attributes)->save();

            if ($password !== null || $mustChange) {
                // Asked for a new password, the app waits for it like the panel does.
                $supplier->tokens()->delete();
            }

            if ($password !== null) {
                // Every other way in goes with it: the account may be changing
                // hands, and a passkey would let the old ones back in.
                $passkeys = $supplier->passkeys()->delete();
                DB::table('supplier_password_reset_tokens')->where('email', $supplier->email)->delete();
            }

            $this->audit->handle(new AuditEntry(
                action: $password !== null ? 'supplier.password_set_by_staff' : 'supplier.password_change_required',
                actorId: $actor->id,
                auditableType: Supplier::class,
                auditableId: $supplier->id,
                after: [
                    'must_change_password' => $mustChange,
                    'password' => $password !== null ? 'set_by_staff' : 'unchanged',
                    'passkeys_removed' => $passkeys,
                ],
                reason: $reason,
                module: 'supplier',
                isSensitive: true,
            ));
        });
    }
}
