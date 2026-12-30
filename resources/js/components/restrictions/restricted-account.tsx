import { Head, Link, type InertiaLinkProps } from '@inertiajs/react';
import { Ban, Lock, ShieldCheck } from '@/components/icons';
import PageContainer from '@/components/page-container';
import {
    ContactSupportButton,
    useCanContactSupport,
} from '@/components/restrictions/restricted-state';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { formatRestrictionEnd } from '@/lib/restrictions';

export type RestrictedAccountProps = {
    restriction: 'suspended' | 'closed';
    /** When a suspension ends by itself (D149); null until it is lifted. */
    suspended_until: string | null;
    business: { name: string; reference: string | null };
    /** Where to send the verification Banij is waiting for, if it is. */
    verification_url: string | null;
};

const icons = { suspended: Ban, closed: Lock };

/**
 * All a suspended (D147) or closed (D148) partner or vendor sees: that the
 * account is, whose it is, and Contact Support, which opens a new ticket. One
 * window for both, as a restricted feature has. Never the reason staff gave.
 */
export default function RestrictedAccount({
    restriction,
    suspended_until,
    business,
    verification_url,
    tickets,
}: RestrictedAccountProps & {
    /** The panel's own list of support tickets. */
    tickets: NonNullable<InertiaLinkProps['href']>;
}) {
    const { t, locale } = useTranslation();
    const canContact = useCanContactSupport();
    const Icon = icons[restriction];
    const words = `account.panel_restricted.${restriction}`;

    return (
        <>
            <Head title={t(`${words}.title`)} />
            <PageContainer
                width="narrow"
                className="flex flex-col items-center justify-center"
            >
                <section
                    className="bg-card flex w-full max-w-lg flex-col items-center gap-5 rounded-2xl border px-5 py-8 text-center shadow-sm sm:px-8 sm:py-10"
                    data-test="account-restricted"
                    data-restriction={restriction}
                >
                    <span className="bg-danger-subtle text-danger border-danger/20 flex size-12 items-center justify-center rounded-xl border shadow-xs">
                        <Icon aria-hidden="true" className="size-5" />
                    </span>
                    <div className="space-y-2">
                        <h1 className="text-xl font-semibold text-balance">
                            {t(`${words}.title`)}
                        </h1>
                        <p className="text-muted-foreground text-sm text-pretty">
                            {t(
                                canContact
                                    ? `${words}.description`
                                    : `${words}.ask_owner`,
                            )}
                        </p>
                    </div>
                    {suspended_until && (
                        <p
                            className="bg-muted rounded-lg px-3 py-2 text-sm font-medium text-balance"
                            data-test="suspended-until"
                        >
                            {t('account.suspension.opens_at', {
                                date: formatRestrictionEnd(
                                    suspended_until,
                                    locale,
                                ),
                            })}
                        </p>
                    )}
                    <p className="text-sm">
                        <span className="font-medium break-words">
                            {business.name}
                        </span>
                        {business.reference && (
                            <span className="text-muted-foreground font-mono">
                                {' · '}
                                {business.reference}
                            </span>
                        )}
                    </p>
                    {canContact && (
                        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                            <ContactSupportButton />
                            <Button variant="outline" asChild>
                                <Link href={tickets}>
                                    {t('account.panel_restricted.tickets')}
                                </Link>
                            </Button>
                        </div>
                    )}
                    {verification_url && (
                        <div className="flex w-full flex-col items-center gap-3 border-t pt-5">
                            <p className="text-sm text-pretty">
                                {t('account.panel_restricted.verification')}
                            </p>
                            <Button variant="outline" asChild>
                                <Link
                                    href={verification_url}
                                    data-test="send-verification"
                                >
                                    <ShieldCheck aria-hidden="true" />
                                    {t(
                                        'account.panel_restricted.send_verification',
                                    )}
                                </Link>
                            </Button>
                        </div>
                    )}
                </section>
            </PageContainer>
        </>
    );
}
