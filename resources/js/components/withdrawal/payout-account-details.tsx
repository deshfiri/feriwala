import { useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { Eye, EyeOff } from '@/components/icons';
import CopyableText from '@/components/copyable-text';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

export type PayoutAccount = {
    type: string;
    type_label: string;
    account_holder_name: string | null;
    account_number: string;
    account_type: string | null;
    bank_name: string | null;
    branch_name: string | null;
    district: string | null;
    routing_number: string | null;
};

/**
 * The whole account a withdrawal is paid to, for making the transfer: asked
 * for on a click, never sent with the page. Each look is written to the audit
 * log on the server. Hiding it forgets it.
 *
 * The values staff type into their bank (holder name, account number, routing
 * number) copy with one click. A refusal (the partner changed the account
 * since, or the withdrawal is not being paid) is shown as a notification.
 */
export default function PayoutAccountDetails({ url }: { url: string }) {
    const { t } = useTranslation();
    const [account, setAccount] = useState<PayoutAccount | null>(null);
    const [loading, setLoading] = useState(false);

    const reveal = async () => {
        setLoading(true);

        try {
            const response = await fetch(url, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const body = (await response.json().catch(() => null)) as {
                account?: PayoutAccount;
                message?: string;
            } | null;

            if (response.ok && body?.account) {
                setAccount(body.account);
            } else {
                toast.error(
                    body?.message ?? t('withdrawal.admin.details_failed'),
                );
            }
        } catch {
            toast.error(t('withdrawal.admin.details_failed'));
        } finally {
            setLoading(false);
        }
    };

    if (account === null) {
        return (
            <Button
                type="button"
                variant="outline"
                size="sm"
                className="mt-4"
                disabled={loading}
                onClick={() => void reveal()}
            >
                {loading ? (
                    <Spinner />
                ) : (
                    <Eye className="size-4" aria-hidden="true" />
                )}
                {t('withdrawal.admin.show_details')}
            </Button>
        );
    }

    const missing = t('withdrawal.admin.not_available');
    const copyable = (value: string | null, label: string) =>
        value ? (
            <CopyableText value={value} label={label} className="text-sm" />
        ) : (
            missing
        );

    const rows: { label: string; value: ReactNode }[] = [
        {
            label: t('withdrawal.admin.account_holder'),
            value: copyable(
                account.account_holder_name,
                t('withdrawal.admin.account_holder'),
            ),
        },
        {
            label: t('withdrawal.admin.account_number'),
            value: copyable(
                account.account_number,
                t('withdrawal.admin.account_number'),
            ),
        },
    ];

    if (account.type === 'bank_account') {
        rows.push(
            {
                label: t('withdrawal.admin.account_type'),
                value: account.account_type ?? missing,
            },
            {
                label: t('withdrawal.admin.bank'),
                value: account.bank_name ?? missing,
            },
            {
                label: t('withdrawal.admin.branch'),
                value: account.branch_name ?? missing,
            },
            {
                label: t('withdrawal.admin.district'),
                value: account.district ?? missing,
            },
            {
                label: t('withdrawal.admin.routing_number'),
                value: copyable(
                    account.routing_number,
                    t('withdrawal.admin.routing_number'),
                ),
            },
        );
    }

    return (
        <div
            className="mt-4 rounded-lg border p-4"
            data-testid="payout-account-details"
        >
            <div className="mb-3 flex items-center justify-between gap-2">
                <p className="text-sm font-medium">{account.type_label}</p>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => setAccount(null)}
                >
                    <EyeOff className="size-4" aria-hidden="true" />
                    {t('withdrawal.admin.hide_details')}
                </Button>
            </div>
            <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                {rows.map((row) => (
                    <div key={row.label} className="min-w-0">
                        <dt className="text-muted-foreground text-xs">
                            {row.label}
                        </dt>
                        <dd className="min-w-0">{row.value}</dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}
