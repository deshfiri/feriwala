import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    ArrowUpRight,
    CalendarClock,
    FileStack,
    Layers,
    ShieldCheck,
    Upload,
    type LucideIcon,
} from '@/components/icons';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

export type KycStanding = {
    status: string | null;
    status_label: string;
    status_tone: StatusTone;
    batch: string | null;
    documents: number;
    submitted_at: string | null;
    reviewed_at: string | null;
    deadline_at: string | null;
    manage_url: string | null;
    review_url: string | null;
};

/**
 * Where a partner's or vendor's KYC stands, the same card on both admin pages:
 * the round's status, the batch it follows, what is in it and when, and the two
 * ways onward — fill it in for them, or open the review.
 */
export default function KycStandingCard({
    kyc,
    actions,
    children,
}: {
    kyc: KycStanding;
    /** More buttons beside "Manage KYC" (a partner's "Request KYC update"). */
    actions?: ReactNode;
    /** Anything the page shows under the facts (a blocker, a note). */
    children?: ReactNode;
}) {
    const { t, locale } = useTranslation();
    const date = (iso: string | null) =>
        iso === null
            ? null
            : new Date(iso).toLocaleDateString(locale, { dateStyle: 'medium' });

    const facts: { icon: LucideIcon; label: string; value: string }[] = [
        {
            icon: Layers,
            label: t('kyc.standing.batch'),
            value: kyc.batch ?? t('kyc.standing.document_list'),
        },
        {
            icon: FileStack,
            label: t('kyc.standing.documents'),
            value: String(kyc.documents),
        },
        ...(kyc.deadline_at
            ? [
                  {
                      icon: CalendarClock,
                      label: t('kyc.standing.due'),
                      value: date(kyc.deadline_at) ?? '—',
                  },
              ]
            : []),
        ...(kyc.submitted_at
            ? [
                  {
                      icon: CalendarClock,
                      label: t('kyc.standing.submitted'),
                      value: date(kyc.submitted_at) ?? '—',
                  },
              ]
            : []),
        ...(kyc.reviewed_at
            ? [
                  {
                      icon: ShieldCheck,
                      label: t('kyc.standing.reviewed'),
                      value: date(kyc.reviewed_at) ?? '—',
                  },
              ]
            : []),
    ];

    return (
        <SectionCard
            title={t('kyc.standing.title')}
            description={t('kyc.standing.help')}
            actions={
                <StatusPill tone={kyc.status_tone} label={kyc.status_label} />
            }
        >
            <div className="grid gap-5">
                <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {facts.map((fact) => {
                        const Icon = fact.icon;

                        return (
                            <div
                                key={fact.label}
                                className="bg-muted/40 flex items-start gap-3 rounded-lg border p-3"
                            >
                                <Icon
                                    className="text-muted-foreground mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground text-xs">
                                        {fact.label}
                                    </dt>
                                    <dd className="truncate text-sm font-medium">
                                        {fact.value}
                                    </dd>
                                </div>
                            </div>
                        );
                    })}
                </dl>

                {children}

                {(kyc.manage_url || kyc.review_url || actions) && (
                    <div className="flex flex-wrap gap-2 border-t pt-4">
                        {kyc.manage_url && (
                            <Button size="sm" asChild>
                                <Link href={kyc.manage_url}>
                                    <Upload aria-hidden="true" />
                                    {t('kyc.manage.action')}
                                </Link>
                            </Button>
                        )}
                        {kyc.review_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={kyc.review_url}>
                                    {t('kyc.manage.open_review')}
                                    <ArrowUpRight aria-hidden="true" />
                                </Link>
                            </Button>
                        )}
                        {actions}
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
