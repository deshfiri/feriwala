import { Form, Head } from '@inertiajs/react';
import {
    CalendarCheck,
    Link2,
    PackageCheck,
    Store,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import StoreVersionCard, {
    type StoreVersion,
} from '@/components/store-version-card';
import Textarea from '@/components/forms/textarea';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Erp/WebsiteController';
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
 * it is live and linked to Banij, its storefront version, maintenance on or
 * off, and every move it has made. Keys, webhooks and syncing are Banij's and
 * are not on this side at all. What Banij wrote about it internally, and who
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
    const [maintenanceOpen, setMaintenanceOpen] = useState(false);

    const date = (value: string | null) =>
        value ? new Date(value).toLocaleDateString(locale) : '—';

    const inMaintenance = website.status === 'maintenance';
    // Older stores went live before the date was kept: their history has it.
    const liveSince =
        website.lifecycle.activated_at ??
        website.history.find((entry) => entry.new_status === 'active')
            ?.changed_at ??
        null;
    const somethingToDo = Boolean(
        storeVersion && (storeVersion.update_available || storeVersion.update),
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

                {section === 'status' && (
                    <>
                        <StatCardGrid>
                            <StatCard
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
                                label={t('website.partner_status.link')}
                                value={
                                    link?.label ??
                                    t('website.partner_link.setting_up')
                                }
                                icon={Link2}
                                tone={linkTones[link?.state ?? ''] ?? 'neutral'}
                            />
                            <StatCard
                                label={t('website.partner_status.version')}
                                value={storeVersion?.version ?? '—'}
                                icon={PackageCheck}
                                tone={
                                    storeVersion?.update_available
                                        ? 'warning'
                                        : 'brand'
                                }
                                hint={
                                    storeVersion?.version
                                        ? t(
                                              storeVersion.update_available
                                                  ? 'website.partner_status.update_available'
                                                  : 'website.partner_status.up_to_date',
                                          )
                                        : undefined
                                }
                            />
                            <StatCard
                                label={t('website.partner_status.live_since')}
                                value={date(liveSince)}
                                icon={CalendarCheck}
                                tone="info"
                            />
                        </StatCardGrid>

                        {somethingToDo && storeVersion && (
                            <StoreVersionCard
                                website={website.id}
                                store={storeVersion}
                                canManage={can.manage}
                            />
                        )}

                        {can.manage && (
                            <SectionCard
                                title={t('website.show.maintenance_title')}
                                badge={
                                    <StatusPill
                                        tone={
                                            inMaintenance
                                                ? 'warning'
                                                : 'success'
                                        }
                                        label={t(
                                            inMaintenance
                                                ? 'website.partner_status.maintenance_on'
                                                : 'website.partner_status.maintenance_off',
                                        )}
                                    />
                                }
                                actionsInline
                                actions={
                                    inMaintenance ? (
                                        <Form
                                            {...WebsiteController.updateMaintenance.form(
                                                website.id,
                                            )}
                                            options={{ preserveScroll: true }}
                                            transform={(data) => ({
                                                ...data,
                                                enabled: 0,
                                            })}
                                        >
                                            {({ processing }) => (
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    disabled={processing}
                                                    data-test="maintenance-off"
                                                >
                                                    {processing && <Spinner />}
                                                    {t(
                                                        'website.show.maintenance_off',
                                                    )}
                                                </Button>
                                            )}
                                        </Form>
                                    ) : (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                setMaintenanceOpen(true)
                                            }
                                            data-test="maintenance-on"
                                        >
                                            <Wrench aria-hidden="true" />
                                            {t('website.show.maintenance_on')}
                                        </Button>
                                    )
                                }
                            >
                                <p className="text-sm">
                                    {inMaintenance
                                        ? website.lifecycle
                                              .maintenance_message ||
                                          t('website.partner_status.closed_now')
                                        : t('website.partner_status.open_now')}
                                </p>
                            </SectionCard>
                        )}

                        <SectionCard title={t('website.show.history')}>
                            {website.history.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.show.no_history')}
                                </p>
                            ) : (
                                <PagedList
                                    items={[...website.history].reverse()}
                                    pageKey="history_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <ol className="before:bg-border relative space-y-4 ps-5 before:absolute before:start-[5px] before:top-1.5 before:bottom-1.5 before:w-px">
                                            {rows.map((entry) => (
                                                <li
                                                    key={entry.id}
                                                    className="relative space-y-1"
                                                >
                                                    <span
                                                        aria-hidden="true"
                                                        className="bg-background border-border absolute -start-5 top-1 size-[11px] rounded-full border-2"
                                                    />
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <StatusPill
                                                            tone={websiteStatusTone(
                                                                entry.new_status,
                                                            )}
                                                            label={
                                                                entry.new_status_label
                                                            }
                                                        />
                                                        <span className="text-muted-foreground text-xs tabular-nums">
                                                            {new Date(
                                                                entry.changed_at,
                                                            ).toLocaleString(
                                                                locale,
                                                                {
                                                                    dateStyle:
                                                                        'medium',
                                                                    timeStyle:
                                                                        'short',
                                                                },
                                                            )}
                                                        </span>
                                                    </div>
                                                    {entry.note && (
                                                        <p className="text-sm">
                                                            {entry.note}
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>
                    </>
                )}
            </WebsiteWorkspace>

            {maintenanceOpen && (
                <MaintenanceDialog
                    websiteId={website.id}
                    initialMessage={website.lifecycle.maintenance_message ?? ''}
                    onClose={() => setMaintenanceOpen(false)}
                />
            )}
        </>
    );
}

/** What customers read while the shop is closed; then it closes. */
function MaintenanceDialog({
    websiteId,
    initialMessage,
    onClose,
}: {
    websiteId: string;
    initialMessage: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [message, setMessage] = useState(initialMessage);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('website.show.maintenance_on')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('website.show.maintenance_hint')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...WebsiteController.updateMaintenance.form(websiteId)}
                    options={{ preserveScroll: true }}
                    transform={(data) => ({ ...data, enabled: 1 })}
                    onSuccess={onClose}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="maintenance-message">
                                    {t('website.show.maintenance_message')}
                                </Label>
                                <Textarea
                                    id="maintenance-message"
                                    name="message"
                                    rows={3}
                                    maxLength={500}
                                    value={message}
                                    onChange={(event) =>
                                        setMessage(event.target.value)
                                    }
                                />
                                <InputError message={errors.message} />
                                <InputError message={errors.status} />
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={onClose}
                                    disabled={processing}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={processing}
                                    data-test="maintenance-confirm"
                                >
                                    {processing && <Spinner />}
                                    {t('website.show.maintenance_on')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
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
