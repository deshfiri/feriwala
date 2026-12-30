import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { UserSearch } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import CustomerHistoryDrawer from './customer-history-drawer';

/**
 * "Check customer history" on an order: opens the customer's record beside the
 * page (D47). One button and one drawer for staff and Partners; the address it
 * is given decides what the server will tell.
 *
 * Not there for a Partner while staff have the history switched off.
 */
export default function CustomerHistoryButton({
    url,
    compact = false,
    shortOnPhone = false,
    size = 'sm',
}: {
    /** Where the history is read from: the staff or the Partner address of one order. */
    url: string;
    /** In a list row: a short word instead of the whole one. */
    compact?: boolean;
    /**
     * In a page header that a phone shares between several buttons: the short
     * word below `sm`, the whole one from it (mobile redesign, 2026-12-15).
     */
    shortOnPhone?: boolean;
    /** `default` beside ordinary buttons, which are taller than small ones on a phone. */
    size?: 'sm' | 'default';
}) {
    const { t } = useTranslation();
    const { customerHistory } = usePage().props;
    const [open, setOpen] = useState(false);

    if (customerHistory === false) {
        return null;
    }

    return (
        <>
            <Button
                type="button"
                variant={compact ? 'ghost' : 'outline'}
                size={size}
                onClick={() => setOpen(true)}
                aria-label={
                    compact || shortOnPhone
                        ? t('fraud.history.open')
                        : undefined
                }
                data-test="customer-history"
            >
                <UserSearch aria-hidden="true" />
                {shortOnPhone && !compact ? (
                    <>
                        <span className="sm:hidden">
                            {t('fraud.history.short')}
                        </span>
                        <span className="max-sm:hidden">
                            {t('fraud.history.open')}
                        </span>
                    </>
                ) : (
                    t(compact ? 'fraud.history.short' : 'fraud.history.open')
                )}
            </Button>
            <CustomerHistoryDrawer
                url={url}
                open={open}
                onOpenChange={setOpen}
                // The page behind shows the order as it was before.
                onChanged={() => router.reload()}
            />
        </>
    );
}
