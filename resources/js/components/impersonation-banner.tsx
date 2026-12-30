import { Form, usePage } from '@inertiajs/react';
import { UserCheck } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { stop } from '@/routes/impersonation';

/**
 * The strip shown on every screen while an administrator is looking at a
 * partner's or a Supplier's dashboard.
 *
 * It is the only way out of a partner visit — the session's identity is the
 * partner for the duration, who has no route back to the admin panel — so it
 * must be on every layout, and it must say plainly whose dashboard this is.
 */
export default function ImpersonationBanner() {
    const { t } = useTranslation();
    const { impersonation } = usePage<{
        impersonation?: { kind: 'partner' | 'supplier'; name: string } | null;
    }>().props;

    if (!impersonation) {
        return null;
    }

    return (
        /*
         * One row from `sm`. On a phone the words get the width to wrap in and
         * the way back is a full-width button under them, an easy target,
         * rather than a small one squeezed in beside a wrapped sentence. Its
         * edges line up with the page's own (`PageContainer`): 16px in on a
         * phone, 24px from `sm`.
         */
        <div
            role="status"
            className="border-warning/40 bg-warning-subtle text-warning flex flex-col gap-2.5 border-b px-4 py-3 text-sm sm:flex-row sm:items-center sm:gap-3 sm:px-6 sm:py-2.5"
        >
            <div className="flex min-w-0 flex-1 items-start gap-3 sm:items-center">
                <UserCheck
                    aria-hidden="true"
                    className="mt-0.5 size-4 shrink-0 sm:mt-0"
                />
                <p className="min-w-0 flex-1 font-medium break-words">
                    {t('account.dashboard_access.banner', {
                        name: impersonation.name,
                    })}
                </p>
            </div>
            <Form {...stop.form()} className="shrink-0">
                {({ processing }) => (
                    <Button
                        type="submit"
                        size="sm"
                        variant="outline"
                        disabled={processing}
                        className="w-full sm:w-auto"
                    >
                        {t('account.dashboard_access.return')}
                    </Button>
                )}
            </Form>
        </div>
    );
}
