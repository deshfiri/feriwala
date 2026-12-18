import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/**
 * "Pay now" on everything due to Banij (owner, 2026-12-18): straight to the
 * payment gateway. The server takes what the wallet can pay first and sends
 * the rest as a payment; the browser only asks. With no billing address yet,
 * the server sends the person to Settings to add it, and back to the wallet.
 */
export default function PayOwedButton({
    url,
    size = 'sm',
    className,
}: {
    url: string;
    size?: 'sm' | 'default';
    className?: string;
}) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState(false);

    const pay = () => {
        if (busy) {
            return;
        }

        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) =>
                    toast.error(
                        Object.values(errors)[0] ??
                            t('payables.errors.pay_failed'),
                    ),
            },
        );
    };

    return (
        <Button
            size={size}
            className={className}
            disabled={busy}
            onClick={pay}
            data-test="pay-owed"
        >
            {busy && <Spinner />}
            {t('payables.pay_now')}
        </Button>
    );
}
