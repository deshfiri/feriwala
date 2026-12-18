import { Form, router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    PayerAddressInputs,
    type PayerAddress,
} from '@/components/payer-address-fields';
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

/**
 * "Pay now" on everything due to Banij (owner, 2026-12-18): straight to the
 * payment gateway. The server takes what the wallet can pay first and sends
 * the rest as a payment; the browser only asks.
 *
 * Every online payment is made with a billing address, kept once given. The
 * first time there is none, a small box asks for it here, and paying goes on
 * from there; after that the button goes straight to the gateway.
 */
export default function PayOwedButton({
    url,
    payerAddress = null,
}: {
    url: string;
    payerAddress?: PayerAddress | null;
}) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState(false);
    const [asking, setAsking] = useState(false);

    const pay = () => {
        if (payerAddress) {
            setAsking(true);

            return;
        }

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
        <>
            <Button
                size="sm"
                disabled={busy}
                onClick={pay}
                data-test="pay-owed"
            >
                {busy && <Spinner />}
                {t('payables.pay_now')}
            </Button>

            {payerAddress && (
                <Dialog open={asking} onOpenChange={setAsking}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('onboarding.checkout.address.heading')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('payables.pay_address_help')}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            action={url}
                            method="post"
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                            data-test="pay-owed-address"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <PayerAddressInputs
                                        current={payerAddress.current}
                                        place={payerAddress.place}
                                        errors={errors}
                                    />

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="w-full"
                                    >
                                        {processing && <Spinner />}
                                        {t('payables.pay_now')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}
