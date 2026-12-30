import { ArrowRight } from '@/components/icons';
import { RestrictionSummary } from '@/components/restrictions/restricted-state';
import { Head, Link } from '@inertiajs/react';
import PartnerOverview, {
    type PartnerKpis,
    type PartnerLists,
} from '@/components/admin-dashboard/partner-overview';
import GreetingCard from '@/components/dashboard/greeting-card';
import LearningDashboardSection from '@/components/learning/learning-dashboard-section';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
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
    /** Deferred — undefined until the follow-up request lands. */
    spend?: DashboardSpend;
    filters: DashboardFilterState;
    /**
     * Which overview applies (D136): sales and profit with Partner Selling or
     * a website, what was bought for a wholesale-only package, or none.
     */
    overview?: 'sales' | 'wholesale' | null;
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
    filters,
    overview = 'sales',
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

                {/* What staff have restricted, and until when (D137). */}
                <RestrictionSummary />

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

                {/* Sales and profit are Partner Selling's; a wholesale-only
                    package sees what it bought (D136). */}
                {overview && (
                    <PartnerOverview
                        kind={overview}
                        filters={filters}
                        websiteOptions={websiteOptions}
                        kpis={kpis}
                        charts={charts}
                        lists={lists}
                    />
                )}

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
        <GreetingCard
            greeting={greeting}
            subtitle={
                standing.needsAttention
                    ? t('dashboard.hero.needs_attention')
                    : t('dashboard.partner.subtitle')
            }
            aside={
                <>
                    <StatusPill tone={standing.tone} label={standing.label} />
                    {standing.action && (
                        <Button asChild size="sm">
                            <Link href={standing.action.href} prefetch>
                                {standing.action.label}
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-4"
                                />
                            </Link>
                        </Button>
                    )}
                </>
            }
        />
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
