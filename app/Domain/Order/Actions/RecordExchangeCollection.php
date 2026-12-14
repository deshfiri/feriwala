<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\OrderReturn;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;

/**
 * Record that the shop collected what the customer owed for a dearer
 * replacement itself, by hand (D35, amended 2027-01-16).
 *
 * The courier's cash on delivery and Banij's payment link are recorded by
 * themselves; this is for the money the Partner took however their shop
 * arranges it, so it records, with who said so and how, that the shop has it.
 * Banij never received it: when the replacement is delivered the Partner is
 * charged Banij's part — its extra wholesale cost and any delivery the customer
 * paid — instead of being credited a share ({@see SettleExchangeShare}), and
 * the courier is not asked to collect it again. A cheaper replacement is not
 * collected but refunded, through the refund the settlement opens.
 *
 * A payment link still open for it is closed, so the customer cannot pay
 * twice; while their online payment is with the gateway waiting for its
 * answer, nothing is recorded.
 *
 * Once: a collection already recorded is returned as it stands.
 */
class RecordExchangeCollection
{
    public const MINIMUM_NOTE = 10;

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ExchangePayments $payments,
    ) {}

    /**
     * @throws ReturnRefused
     * @throws AuthorizationException
     */
    public function handle(User $actor, OrderReturn $return, string $how): OrderReturn
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Refund))) {
            throw new AuthorizationException('This account may not record a collection.');
        }

        $how = trim($how);

        if (mb_strlen($how) < self::MINIMUM_NOTE) {
            throw ReturnRefused::decisionNeedsAReason();
        }

        $recorded = false;

        try {
            $case = $this->payments->underSettlementLocks($return, function () use ($return, &$recorded): OrderReturn {
                return $this->collect($return, $recorded);
            });
        } catch (LockTimeout) {
            throw ReturnRefused::exchangePaymentInFlight();
        }

        $return->setRawAttributes($case->getAttributes(), sync: true);

        if ($recorded) {
            $this->audit->handle(new AuditEntry(
                action: 'order_return.exchange_difference_collected',
                actorId: $actor->id,
                auditableType: OrderReturn::class,
                auditableId: $case->id,
                after: [
                    'reference' => $case->reference,
                    'exchange_number' => $case->exchange_number,
                    'amount' => $case->exchange_customer_due?->toDecimal(),
                    'collected_by' => 'shop',
                ],
                note: $how,
                accountId: $case->business_account_id,
                module: PermissionModule::ReturnCase->value,
            ));
        }

        return $case;
    }

    /**
     * @throws ReturnRefused
     */
    protected function collect(OrderReturn $return, bool &$recorded): OrderReturn
    {
        return $this->database->transaction(function () use ($return, &$recorded) {
            /** @var OrderReturn $locked */
            $locked = OrderReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->exchange_difference_state === 'collected') {
                return $locked;
            }

            if ($locked->exchange_difference_state !== 'collection_pending') {
                throw ReturnRefused::nothingToCollect();
            }

            if ($this->payments->inFlight($locked)) {
                throw ReturnRefused::exchangePaymentInFlight();
            }

            $locked->forceFill(['exchange_difference_state' => 'collected', 'exchange_collected_by' => 'shop'])->save();
            $this->payments->closeOpen($locked);
            $recorded = true;

            return $locked;
        });
    }
}
