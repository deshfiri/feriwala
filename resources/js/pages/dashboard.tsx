import { Head, Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import PartnerOverview, {
    type PartnerKpis,
    type PartnerLists,
} from '@/components/admin-dashboard/partner-overview';
import LearningDashboardSection from '@/components/learning/learning-dashboard-section';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { dashboard } from '@/routes';
import { create as kycCreate } from '@/routes/kyc';
import type {
    DashboardGreeting,
    DashboardSpend,
    DashboardStanding,
} from '@/types';
import type {
    DashboardCharts,
    DashboardFilterState,
    DashboardOption,
} from '@/types/admin-dashboard';
import type { LearningDashboard } from '@/types/learning';

type Props = {
    greeting: DashboardGreeting;
    standing: DashboardStanding;
    /** What this account could spend right now — the wallet page's own "usable" figure. Null when no wallet exists yet. */
    walletUsable: Money | null;
    /** Deferred — undefined until the follow-up request lands. */
    spend?: DashboardSpend;
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    generatedAt: string;
    /** Deferred: the business overview below the fold. */
    kpis?: PartnerKpis;
    charts?: DashboardCharts;
    lists?: PartnerLists;
    /** Deferred: the Learning Center's newest videos, at the bottom. */
    learning?: LearningDashboard;
    /** Banij is waiting on this business's verification: asked again, or sent back. */
    kycRequest?: {
        kind: 'verify_again' | 'sent_back';
        deadline_at: string | null;
    } | null;
};

/**
 * The ERP home screen (§33.3).
 *
 * Everything here has an activated business account: `business.activated` sends
 * an unactivated one to the stepper and platform staff to their own queues, so
 * there is no funnel and no admin panel on this page.
 *
 * The two-thirds / one-third split repeats down the page — the wide column
 * carries what changes over time, the narrow one carries the figure that
 * summarises it.
 */
export default function Dashboard({
    greeting,
    standing,
    walletUsable,
    filters,
    websiteOptions,
    kpis,
    charts,
    lists,
    learning,
    kycRequest = null,
}: Props) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('dashboard.title')} />

            <PageContainer>
                <DashboardHeader greeting={greeting} standing={standing} />

                {/* Banij is waiting on their verification: said first, with the
                    way to it, not left for them to find under a menu. */}
                {kycRequest && (
                    <Notice
                        tone="warning"
                        title={
                            kycRequest.kind === 'verify_again'
                                ? t('kyc.submission.verify_again_title')
                                : t('kyc.submission.feedback_title')
                        }
                        action={
                            <Button asChild size="sm">
                                <Link href={kycCreate()}>
                                    {t('dashboard.kyc_request.open')}
                                    <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                        }
                        data-test="dashboard-kyc-request"
                    >
                        {kycRequest.deadline_at
                            ? t('kyc.submission.verify_again_due', {
                                  date: new Date(
                                      kycRequest.deadline_at,
                                  ).toLocaleDateString(locale, {
                                      dateStyle: 'medium',
                                  }),
                              })
                            : t('dashboard.kyc_request.help')}
                    </Notice>
                )}

                <PartnerOverview
                    walletUsable={walletUsable}
                    filters={filters}
                    websiteOptions={websiteOptions}
                    kpis={kpis}
                    charts={charts}
                    lists={lists}
                />

                <LearningDashboardSection learning={learning} />
            </PageContainer>
        </>
    );
}

/**
 * The top of the page, kept slim: who this is, how the account stands, and the
 * one thing to do about it when there is something to do. Everything else is
 * the business overview below.
 */
function DashboardHeader({
    greeting,
    standing,
}: {
    greeting: DashboardGreeting;
    standing: DashboardStanding;
}) {
    const { t } = useTranslation();

    return (
        <header className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
            <div className="min-w-0 space-y-1">
                <h1 className="text-xl font-semibold tracking-tight text-balance sm:text-2xl">
                    {greeting.name === ''
                        ? t('dashboard.greeting.fallback')
                        : t(`dashboard.greeting.${greeting.period}`, {
                              name: greeting.name,
                          })}
                </h1>
                <p className="text-muted-foreground text-sm text-balance">
                    {standing.needsAttention
                        ? t('dashboard.hero.needs_attention')
                        : t('dashboard.partner.subtitle')}
                </p>
            </div>

            <div className="flex flex-wrap items-center gap-3">
                <StatusPill tone={standing.tone} label={standing.label} />
                {standing.action && (
                    <Button asChild size="sm">
                        <Link href={standing.action.href} prefetch>
                            {standing.action.label}
                            <ArrowRight aria-hidden="true" className="size-4" />
                        </Link>
                    </Button>
                )}
            </div>
        </header>
    );
}

Dashboard.layout = () => ({
    breadcrumbs: [
        {
            title: 'nav.dashboard',
            href: dashboard(),
        },
    ],
});
