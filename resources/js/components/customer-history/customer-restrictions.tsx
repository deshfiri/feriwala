import { useState } from 'react';
import { Lock } from '@/components/icons';
import Notice from '@/components/notice';
import RestrictionsPanel from '@/components/restrictions/restrictions-panel';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { formatRestrictionEnd } from '@/lib/restrictions';
import type { CustomerHistory, CustomerRestriction } from './types';

/**
 * What Banij stopped for this customer's number on every website (D137), as
 * staff and the shop both see it: the feature and when it ends, never why.
 */
export function CustomerRestrictionsNotice({
    restrictions,
}: {
    restrictions: CustomerRestriction[];
}) {
    const { t } = useTranslation();

    if (restrictions.length === 0) {
        return null;
    }

    return (
        <Notice
            tone="warning"
            icon={Lock}
            title={t('restriction.customer.notice_title')}
            data-test="customer-restrictions"
        >
            <RestrictionPills restrictions={restrictions} />
        </Notice>
    );
}

/** One pill per feature, with its end beside it. */
export function RestrictionPills({
    restrictions,
}: {
    restrictions: CustomerRestriction[];
}) {
    const { t, locale } = useTranslation();

    return (
        <ul className="mt-2 flex flex-wrap gap-2">
            {restrictions.map((row) => (
                <li key={row.feature}>
                    <StatusPill
                        tone="warning"
                        icon={Lock}
                        // A narrow drawer wraps the end onto a second line, never cuts it.
                        className="h-auto py-0.5 whitespace-normal"
                        label={`${row.label} · ${
                            row.ends_at
                                ? t('restriction.panel.until', {
                                      date: formatRestrictionEnd(
                                          row.ends_at,
                                          locale,
                                      ),
                                  })
                                : t('restriction.panel.until_removed')
                        }`}
                    />
                </li>
            ))}
        </ul>
    );
}

/**
 * "Restrictions" in the drawer's footer, for staff: opens the same panel a
 * partner's or a vendor's page has, for this customer's number.
 */
export function CustomerRestrictionsButton({
    history,
    onSaved,
}: {
    history: CustomerHistory;
    onSaved: () => void;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const panel = history.restriction_panel;
    const urls = history.urls.restrictions;

    if (!panel || !history.customer.has_number) {
        return null;
    }

    const count = panel.in_force.length;

    return (
        <>
            <Button
                type="button"
                size="sm"
                variant="outline"
                onClick={() => setOpen(true)}
                data-test="customer-restrictions-open"
            >
                <Lock />
                {count > 0
                    ? t('restriction.panel.pill', { count })
                    : t('restriction.customer.action')}
            </Button>
            <RestrictionsPanel
                open={open}
                onOpenChange={setOpen}
                panel={panel}
                canRestrict={urls !== null}
                subject="customer"
                onSaved={onSaved}
                urls={{
                    store: urls?.store ?? '',
                    update: (id) =>
                        (urls?.update ?? '').replace('__restriction__', id),
                    remove: urls?.remove ?? '',
                }}
            />
        </>
    );
}
