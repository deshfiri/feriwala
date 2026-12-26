<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Notifications\Supplier\SupplierOrderAllocated;
use App\Support\Localization\Locale;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells a vendor it has a new order line to supply (D131): in the panel and by
 * email, and by SMS while staff have that text switched on. Called when the
 * line's payable is first accrued, and sent only once the transaction that
 * made it commits, so a refused allocation never tells anyone anything.
 */
class NotifySupplierOfOrder
{
    public function __construct(
        protected SmsProvider $sms,
        protected SmsEventSwitch $smsEvents,
        protected Translator $translator,
    ) {}

    public function handle(SupplierPayable $payable): void
    {
        DB::afterCommit(function () use ($payable) {
            $payable->loadMissing(['supplier', 'order', 'orderItem', 'stockOrder']);
            $supplier = $payable->supplier;

            $supplier->notify((new SupplierOrderAllocated($payable))->locale($supplier->locale));

            if (blank($supplier->mobile) || ! $this->smsEvents->isEnabledFor(SmsEvent::SupplierOrderAllocated->value)) {
                return;
            }

            try {
                $locale = Locale::parse($supplier->locale);

                $this->sms->send(new SmsMessage(
                    to: (string) $supplier->mobile,
                    body: $this->translator->get('sms.templates.supplier_order_allocated', [
                        'reference' => $payable->order->reference ?? $payable->stockOrder?->reference,
                        'quantity' => (string) $payable->quantity,
                    ], $locale->value),
                    locale: $locale,
                    event: SmsEvent::SupplierOrderAllocated->value,
                ));
            } catch (Throwable) {
                // The panel entry and the email have gone; a failed text is not
                // a reason to lose either.
            }
        });
    }
}
