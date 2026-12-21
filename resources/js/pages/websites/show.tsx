import { Head } from '@inertiajs/react';
import { CalendarCheck, Link2, PackageCheck, Store } from 'lucide-react';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import StoreVersionCard, {
    type StoreVersion,
} from '@/components/store-version-card';
import WebsiteWorkspace from '@/components/website-workspace';
import { useTranslation } from '@/hooks/use-translation';
import { websiteStatusTone } from '@/lib/website';
import { OVERVIEW_SECTIONS, useSection } from '@/lib/website-sections';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { WebsiteDetail } from '@/types/website';

type Props = {
    website: WebsiteDetail;
    /** Whether the store is linked to Banij, in a word (owner, 2026-12-21). */
    link?: { state: string; label: string };
    store_version?: StoreVersion | null;
    can: { pay: boolean; manage: boolean };
};

const linkTones: Record<string, StatCardTone> = {
    connected: 'success',
    checking: 'warning',
    setting_up: 'neutral',
};

const statusTones: Record<string, StatCardTone> = {
    success: 'success',
    warning: 'warning',
    danger: 'danger',
    info: 'info',
    neutral: 'neutral',
};

/**
 * A partner's storefront, as its owner needs it (owner, 2026-12-21): whether
 * it is live and linked to Banij, its storefront version and its updates.
 * The history of its moves is staff's to read (D94). Keys, webhooks, syncing and maintenance are Banij's and are not
 * on this side at all. What Banij wrote about it internally, and who
 * decided, never arrive in the props.
 */
export default function WebsiteShow({
    website,
    link,
    store_version: storeVersion = null,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const section = useSection(OVERVIEW_SECTIONS);

    const date = (value: string | null) =>
        value
            ? new Date(value).toLocaleDateString(locale, {
                  dateStyle: 'medium',
              })
            : '—';

    // Older stores went live before the date was kept: their history has it.
    const liveSince =
        website.lifecycle.activated_at ??
        website.history.find((entry) => entry.new_status === 'active')
            ?.changed_at ??
        null;
    // Always there for a linked store, up to date or not (owner, 2026-12-21).
    const showsUpdates = Boolean(
        storeVersion &&
        (storeVersion.connected ||
            storeVersion.update_available ||
            storeVersion.update),
    );

    return (
        <>
            <Head title={website.name} />

            <WebsiteWorkspace
                website={website}
                current={section}
                canManage={can.manage}
            >
                <PageHeader title={t(`website.menu.${section}`)} />

                {website.lifecycle.suspension_reason && (
                    <Notice tone="danger" role="status">
                        {website.lifecycle.suspension_reason}
                    </Notice>
                )}

                {website.lifecycle.grace_ends_at && (
                    <Notice tone="warning" role="status">
                        {t('website.notes.grace_period')}{' '}
                        {t('website.show.expires', {
                            date: date(website.lifecycle.grace_ends_at),
                        })}
                    </Notice>
                )}

                {website.status === 'maintenance' && (
                    <Notice tone="warning" role="status">
                        {website.lifecycle.maintenance_message ||
                            t('website.partner_status.closed_now')}
                    </Notice>
                )}

                {section === 'status' && (
                    <>
                        <StatCardGrid className="min-[1400px]:grid-cols-4 lg:grid-cols-2">
                            <StatCard
                                size="compact"
                                label={t('website.partner_status.store')}
                                value={website.status_label}
                                icon={Store}
                                tone={
                                    statusTones[
                                        websiteStatusTone(website.status)
                                    ] ?? 'neutral'
                                }
                            />
                            <StatCard
                                size="compact"
                                label={t('website.partner_status.link')}
                                value={
                                    link?.label ??
                                    t('website.partner_link.setting_up')
                                }
                                icon={Link2}
                                tone={linkTones[link?.state ?? ''] ?? 'neutral'}
                            />
                            <StatCard
                                size="compact"
                                label={t('website.partner_status.version')}
                                value={storeVersion?.version ?? '—'}
                                icon={PackageCheck}
                                tone={
                                    storeVersion?.update_available
                                        ? 'warning'
                                        : 'brand'
                                }
                            />
                            <StatCard
                                size="compact"
                                label={t('website.partner_status.live_since')}
                                value={date(liveSince)}
                                icon={CalendarCheck}
                                tone="info"
                            />
                        </StatCardGrid>

                        {showsUpdates && storeVersion && (
                            <StoreVersionCard
                                website={website.id}
                                store={storeVersion}
                                canManage={can.manage}
                            />
                        )}
                    </>
                )}
            </WebsiteWorkspace>
        </>
    );
}

WebsiteShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
