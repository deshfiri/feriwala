import { Head, Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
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
    /** What the business owes Banij and has not paid; null when nothing is. */
    owed?: { amount: Money; url: string } | null;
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
    websiteOptions,
    kpis,
    charts,
    lists,
    learning,
    kycRequest = null,
    owed = null,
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

                {/* Owed to Banij (losses on sales, unpaid charges): said while any
                    is owed, with the way to pay it. */}
                {owed && (
                    <Notice
                        tone="warning"
                        title={t('dashboard.owed.title', {
                            amount: owed.amount.formatted,
                        })}
                        action={
                            <Button asChild size="sm">
                                <Link href={owed.url}>
                                    {t('dashboard.owed.pay')}
                                    <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                        }
                        data-test="dashboard-owed"
                    >
                        {t('dashboard.owed.help')}
                    </Notice>
                )}

                <PartnerOverview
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
