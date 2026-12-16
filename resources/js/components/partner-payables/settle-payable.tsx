import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SettlePayable } from '@/components/partner-payables/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { create as topUp } from '@/routes/wallet/top-up';

/**
 * Paying what is owed: from the wallet, as far as it has money to spend, or
 * online, which adds money to the wallet and settles from it as it arrives. The
 * amounts are the server's; nothing is worked out here.
 */
export default function SettlePayableButton({
    settle,
}: {
    settle: SettlePayable;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { due, from_wallet: fromWallet } = settle;
    const coversAll = fromWallet?.amount === due.amount;

    const pay = () => {
        if (busy) {
            return;
        }

        router.post(
            settle.url,
            {},
            {
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onFinish: () => setBusy(false),
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onSuccess: () => setOpen(false),
            },
        );
    };

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                {t('payables.settle.button')}
            </Button>

            <Dialog open={open} onOpenChange={(next) => !busy && setOpen(next)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('payables.settle.title')}</DialogTitle>
                        <DialogDescription>
                            {t('payables.settle.body', {
                                amount: due.formatted,
                            })}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3 text-sm">
                        <section className="border-border space-y-3 rounded-lg border p-4">
                            <div className="space-y-1">
                                <h3 className="font-medium">
                                    {t('payables.settle.wallet')}
                                </h3>
                                <p className="text-muted-foreground">
                                    {fromWallet === null
                                        ? t('payables.settle.wallet_empty')
                                        : t(
                                              coversAll
                                                  ? 'payables.settle.wallet_full'
                                                  : 'payables.settle.wallet_part',
                                              { amount: fromWallet.formatted },
                                          )}
                                </p>
                            </div>
                            {fromWallet && (
                                <Button
                                    className="w-full"
                                    disabled={busy}
                                    onClick={pay}
                                    data-test="pay-from-wallet"
                                >
                                    {busy && <Spinner />}
                                    {t('payables.settle.pay_wallet', {
                                        amount: fromWallet.formatted,
                                    })}
                                </Button>
                            )}
                        </section>

                        {settle.top_up && !coversAll && (
                            <section className="border-border space-y-3 rounded-lg border p-4">
                                <div className="space-y-1">
                                    <h3 className="font-medium">
                                        {t('payables.settle.online')}
                                    </h3>
                                    <p className="text-muted-foreground">
                                        {t('payables.settle.online_body', {
                                            amount: settle.top_up.formatted,
                                        })}
                                    </p>
                                </div>
                                <Button
                                    asChild
                                    className="w-full"
                                    variant={fromWallet ? 'outline' : 'default'}
                                >
                                    <Link href={topUp()}>
                                        {t('payables.settle.pay_online')}
                                    </Link>
                                </Button>
                            </section>
                        )}

                        {error && (
                            <p className="text-danger" role="alert">
                                {error}
                            </p>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
