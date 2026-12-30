import { useState, type ComponentProps } from 'react';
import { Ban, RotateCcw } from '@/components/icons';
import ReasonDialog from '@/components/forms/reason-dialog';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

/** One thing still open between Banij and the account holder (D148). */
export type UnsettledItem = {
    key: string;
    label: string;
    count: number | null;
    /** What it comes to, when that is known: shown instead of the count. */
    amount: Money | null;
    /** Where staff settle it; null when this person may not open that page. */
    url: string | null;
};

/**
 * Closing a partner's or vendor's account, or opening a closed one again
 * (D148): the last card of the access tab on both pages, never a button at the
 * top. While anything is not settled the card lists it and the button waits;
 * the server refuses to close it all the same.
 */
export default function ClosureCard({
    closed,
    holder,
    unsettled,
    form,
    noteName,
}: {
    closed: boolean;
    holder: 'partner' | 'vendor';
    unsettled: UnsettledItem[];
    /** Where it goes: closing or reopening, the partner's or the vendor's. */
    form: ComponentProps<typeof ReasonDialog>['form'];
    /** What that route calls the note for the account holder. */
    noteName: 'feedback' | 'note';
}) {
    const { t } = useTranslation();
    const mode = closed ? 'reopen' : 'close';
    // Which one was asked for: once done, the pop-up of the other is not open.
    const [asking, setAsking] = useState<'close' | 'reopen' | null>(null);
    const settled = unsettled.length === 0;
    const label = t(`account.closure.${mode}`);
    const dialog = {
        open: asking === mode,
        onClose: () => setAsking(null),
        form,
        confirmLabel: label,
        note: { name: noteName, label: t('account.closure.note') },
    };

    return (
        <SectionCard
            title={label}
            badge={
                closed ? (
                    <StatusPill
                        tone="neutral"
                        label={t('account.closure.is_closed')}
                    />
                ) : (
                    <StatusPill
                        tone={settled ? 'success' : 'warning'}
                        label={t(
                            `account.closure.${settled ? 'all_settled' : 'not_settled'}`,
                        )}
                    />
                )
            }
            tone={closed ? 'default' : 'destructive'}
            actions={
                <Button
                    variant={closed ? 'default' : 'destructive'}
                    disabled={!closed && !settled}
                    onClick={() => setAsking(mode)}
                    data-test={`account-${mode}`}
                >
                    {closed ? <RotateCcw /> : <Ban />}
                    {label}
                </Button>
            }
        >
            <p className="text-sm">
                {t(
                    `account.closure.${closed ? 'can_reopen' : settled ? 'can_close' : 'cannot_close'}`,
                )}
            </p>

            {!closed && !settled && (
                <ul
                    className="divide-border mt-3 divide-y border-t text-sm"
                    data-test="account-unsettled"
                >
                    {unsettled.map((item, index) => (
                        <li
                            // A wallet in each currency has a line of its own.
                            key={`${item.key}-${index}`}
                            className="flex items-center justify-between gap-4 py-3 last:pb-0"
                        >
                            {item.url === null ? (
                                <span>{item.label}</span>
                            ) : (
                                <TextLink href={item.url}>
                                    {item.label}
                                </TextLink>
                            )}
                            {item.amount === null ? (
                                <span className="tabular-nums">
                                    {item.count}
                                </span>
                            ) : (
                                <MoneyAmount amount={item.amount} />
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {closed ? (
                <ReasonDialog
                    key="reopen"
                    {...dialog}
                    title={t('account.closure.reopen_title')}
                    description={t('account.closure.reopen_description')}
                    context="account_reopen"
                />
            ) : (
                <ReasonDialog
                    key="close"
                    {...dialog}
                    title={t('account.closure.close_title')}
                    description={t(`account.closure.close_${holder}`)}
                    context="account_close"
                    destructive
                />
            )}
        </SectionCard>
    );
}
