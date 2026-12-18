import { Head } from '@inertiajs/react';
import BackLink from '@/components/back-link';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/deletions';
import type { DeletionQueueRow } from '@/types';

type Request = DeletionQueueRow & {
    reason: string;
    decision_note: string | null;
};

/**
 * One past request to have an account erased, kept as history.
 *
 * Banij no longer erases or deletes accounts: an account that should stop is
 * deactivated by authorised staff, keeping every record. So this screen only
 * shows what was asked and what was decided; there is nothing to approve.
 */
export default function AdminDeletionsShow({
    request,
    notice,
}: {
    request: Request;
    notice: string;
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('deletion.admin.review_title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={request.name ?? t('deletion.admin.review_title')}
                    description={t(`deletion.kind.${request.kind}`)}
                    back={{ href: index(), label: t('deletion.admin.back') }}
                    actions={
                        <StatusPill
                            tone={
                                request.status === 'pending'
                                    ? 'warning'
                                    : 'neutral'
                            }
                            label={request.status_label}
                        />
                    }
                />

                <Notice tone="info" title={t('deletion.admin.history_title')}>
                    {notice}
                </Notice>

                <SectionCard title={t('deletion.admin.request')}>
                    <dl className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('deletion.admin.columns.requester')}
                            </dt>
                            <dd className="font-medium break-words">
                                {request.email}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('deletion.admin.columns.requested')}
                            </dt>
                            <dd className="font-medium">
                                {new Date(
                                    request.requested_at,
                                ).toLocaleDateString(locale, {
                                    day: 'numeric',
                                    month: 'short',
                                    year: 'numeric',
                                })}
                            </dd>
                        </div>
                        <div className="sm:col-span-2">
                            <dt className="text-muted-foreground text-xs">
                                {t('deletion.your_reason')}
                            </dt>
                            <dd className="break-words">{request.reason}</dd>
                        </div>
                        {request.decision_note && (
                            <div className="sm:col-span-2">
                                <dt className="text-muted-foreground text-xs">
                                    {t('deletion.admin.note')}
                                </dt>
                                <dd className="break-words">
                                    {request.decision_note}
                                </dd>
                            </div>
                        )}
                    </dl>
                </SectionCard>

                <Button
                    variant="ghost"
                    size="sm"
                    asChild
                    className="w-fit max-sm:-ml-3"
                >
                    <BackLink href={index()}>
                        {t('deletion.admin.back')}
                    </BackLink>
                </Button>
            </PageContainer>
        </>
    );
}

AdminDeletionsShow.layout = {
    breadcrumbs: [
        { title: 'nav.deletion_requests', href: index() },
        { title: 'deletion.admin.review_title', href: index() },
    ],
};
