import { Head, Link, usePage } from '@inertiajs/react';
import { LifeBuoy, Lock } from '@/components/icons';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { useWorkingAccount } from '@/hooks/use-working-account';
import {
    formatRestrictionEnd,
    useRestrictions,
    type Restriction,
} from '@/lib/restrictions';
import { cn } from '@/lib/utils';
import { create as createVendorTicket } from '@/routes/supplier/support';
import { create as createTicket } from '@/routes/support';

/**
 * What a restricted feature looks like to the account (D137): the lock,
 * "Access Restricted", one line, when it ends, and Contact Support, which
 * opens a new support ticket. Never the reason staff gave.
 */
function useRestrictedWords(restriction: Restriction) {
    const { t, locale } = useTranslation();

    const until = restriction.ends_at
        ? t('restriction.locked.until', {
              date: formatRestrictionEnd(restriction.ends_at, locale),
          })
        : null;

    return {
        title: t('restriction.locked.title'),
        description: [t('restriction.locked.description'), until]
            .filter(Boolean)
            .join(' '),
    };
}

/**
 * Contact Support, for whoever may open a ticket for the business, and any
 * vendor: it opens a new support ticket on their own panel.
 */
export function useCanContactSupport(): boolean {
    const account = useWorkingAccount();
    const { supplierAccount } = usePage<{ supplierAccount?: unknown }>().props;

    // A vendor is one login, and always may (D137, release 2).
    return Boolean(supplierAccount) || account?.managesSupport === true;
}

export function ContactSupportButton({
    size = 'default',
}: {
    size?: 'default' | 'sm';
}) {
    const { t } = useTranslation();
    const { supplierAccount } = usePage<{ supplierAccount?: unknown }>().props;

    return (
        <Button size={size} asChild data-test="restriction-contact">
            <Link
                href={supplierAccount ? createVendorTicket() : createTicket()}
            >
                <LifeBuoy aria-hidden="true" className="size-4" />
                {t('restriction.locked.contact')}
            </Link>
        </Button>
    );
}

/** A whole section locked, in place of what it holds. */
export function RestrictedState({
    restriction,
    className,
}: {
    restriction: Restriction;
    className?: string;
}) {
    const words = useRestrictedWords(restriction);
    const canContact = useCanContactSupport();

    return (
        <div data-test="restricted-state" data-feature={restriction.feature}>
            <EmptyState
                icon={Lock}
                title={words.title}
                description={words.description}
                action={canContact ? <ContactSupportButton /> : undefined}
                className={className ?? 'bg-card rounded-xl border shadow-sm'}
            />
        </div>
    );
}

/** Only some actions of a page locked: said above what still works. */
export function RestrictedNotice({
    restriction,
    named = false,
    className,
}: {
    restriction: Restriction;
    /** Say which feature, where a page covers more than one. */
    named?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const words = useRestrictedWords(restriction);
    const canContact = useCanContactSupport();

    return (
        <Notice
            tone="warning"
            icon={Lock}
            title={
                named
                    ? `${words.title}: ${t(`status.restricted_feature.${restriction.feature}`)}`
                    : words.title
            }
            action={canContact ? <ContactSupportButton size="sm" /> : undefined}
            className={className}
            data-test="restricted-notice"
            data-feature={restriction.feature}
        >
            {words.description}
        </Notice>
    );
}

/**
 * A restricted page as the server sends it: its own heading and place in
 * the menu, holding only the locked state. None of the page's own data
 * came with it.
 */
export function RestrictedPage({
    title,
    restriction,
    width,
}: {
    title: string;
    restriction: Restriction;
    width?: 'narrow' | 'full';
}) {
    return (
        <>
            <Head title={title} />
            <PageContainer {...(width ? { width } : {})}>
                <PageHeader title={title} />
                <RestrictedState restriction={restriction} />
            </PageContainer>
        </>
    );
}

/**
 * One notice for each of these features that is restricted, named where the
 * page covers more than one, above what still works on the page.
 */
export function RestrictionNotices({
    features,
    className,
}: {
    features: string[];
    className?: string;
}) {
    const restrictions = useRestrictions().filter((row) =>
        features.includes(row.feature),
    );

    if (restrictions.length === 0) {
        return null;
    }

    return (
        <div className={cn('space-y-3', className)}>
            {restrictions.map((restriction) => (
                <RestrictedNotice
                    key={restriction.feature}
                    restriction={restriction}
                    named={features.length > 1}
                />
            ))}
        </div>
    );
}

/**
 * On the dashboard: every feature restricted for the account and when each
 * ends, in one notice (D137). Nothing at all when none is.
 */
export function RestrictionSummary({ className }: { className?: string }) {
    const { t, locale } = useTranslation();
    const restrictions = useRestrictions();
    const canContact = useCanContactSupport();

    if (restrictions.length === 0) {
        return null;
    }

    return (
        <Notice
            tone="warning"
            icon={Lock}
            title={t('restriction.locked.summary_title')}
            action={canContact ? <ContactSupportButton size="sm" /> : undefined}
            className={className}
            data-test="restriction-summary"
        >
            <ul className="list-disc space-y-0.5 pl-5">
                {restrictions.map((row) => {
                    const feature = t(
                        `status.restricted_feature.${row.feature}`,
                    );

                    return (
                        <li key={row.feature}>
                            {row.ends_at
                                ? t('restriction.locked.summary_item_until', {
                                      feature,
                                      date: formatRestrictionEnd(
                                          row.ends_at,
                                          locale,
                                      ),
                                  })
                                : feature}
                        </li>
                    );
                })}
            </ul>
        </Notice>
    );
}
