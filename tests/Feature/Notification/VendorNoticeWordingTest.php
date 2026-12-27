<?php

use App\Domain\Supplier\Enums\SupplierWithdrawalStatus;
use App\Notifications\Supplier\SupplierLifecycleNotification;

/*
 * Every notice a vendor can be sent says something, in both languages. A notice
 * with no wording of its own shows its event name instead ("supplier.payable_settled"),
 * which is what six money notices did until the Platform fee (D140).
 */

/** @return array<string, array{0: string}> every event a vendor notice can carry */
function vendorNoticeEvents(): array
{
    $events = [];

    foreach (glob(dirname(__DIR__, 3).'/app/Notifications/Supplier/*.php') ?: [] as $file) {
        $class = 'App\\Notifications\\Supplier\\'.basename($file, '.php');

        if (! is_subclass_of($class, SupplierLifecycleNotification::class)) {
            continue;
        }

        $key = new ReflectionMethod($class, 'eventKey');
        $lines = array_slice(file((string) $key->getFileName()) ?: [], $key->getStartLine() - 1, $key->getEndLine() - $key->getStartLine() + 1);
        preg_match_all("/'([a-z]+\.[a-z_.]+)'/", implode('', $lines), $found);

        foreach ($found[1] as $event) {
            // One notice for a withdrawal, named by where the request stands.
            $names = $event !== 'supplier.withdrawal_' ? [$event] : array_map(
                fn (SupplierWithdrawalStatus $status) => $event.$status->value,
                [SupplierWithdrawalStatus::Requested, SupplierWithdrawalStatus::Rejected, SupplierWithdrawalStatus::Paid, SupplierWithdrawalStatus::Failed],
            );

            foreach ($names as $name) {
                $events[$name] = [$name];
            }
        }
    }

    return $events;
}

it('has a title and a line for it', function (string $event) {
    foreach (['en', 'bn'] as $locale) {
        app()->setLocale($locale);

        expect(SupplierLifecycleNotification::line($event, 'title'))->not->toBe($event)
            ->and(SupplierLifecycleNotification::line($event, 'description'))->not->toBe($event);
    }
})->with(vendorNoticeEvents());

it('knows every one of them', function () {
    expect(vendorNoticeEvents())->toHaveKeys([
        'supplier.payable_settled', 'supplier.payable_reversal_settled', 'supplier.goods_approved', 'supplier.goods_rejected',
        'supplier.withdrawal_requested', 'supplier.withdrawal_rejected', 'supplier.withdrawal_paid', 'supplier.withdrawal_failed',
    ]);
});
