import { router, usePage } from '@inertiajs/react';
import { UserSearch } from 'lucide-react';
import { useState } from 'react';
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
}: {
    /** Where the history is read from: the staff or the Partner address of one order. */
    url: string;
    /** In a list row: a short word instead of the whole one. */
    compact?: boolean;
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
                size="sm"
                onClick={() => setOpen(true)}
                aria-label={compact ? t('fraud.history.open') : undefined}
                data-test="customer-history"
            >
                <UserSearch aria-hidden="true" />
                {t(compact ? 'fraud.history.short' : 'fraud.history.open')}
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
