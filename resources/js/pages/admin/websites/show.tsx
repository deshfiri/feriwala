import { Form, Head, Link } from '@inertiajs/react';
import { ShoppingBag, Trash2 } from 'lucide-react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import WebsiteStatusMover, {
    type StatusMove,
} from '@/components/website-status-mover';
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
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import { websiteStatusTone } from '@/lib/website';
import { index as adminOrders } from '@/routes/admin/orders';
import { index } from '@/routes/admin/websites';
import { useAdminSection } from '@/lib/website-sections';
import type { WebsiteDetail } from '@/types/website';
import ReasonTextarea from '@/components/forms/reason-textarea';

type Props = {
    website: WebsiteDetail;
    can: {
        administer: boolean;
        manage_integration?: boolean;
        /** Whether the viewer may open the platform's order list. */
        view_orders?: boolean;
    };
    /** Active, Inactive, Suspended or Maintenance, as the map allows. */
    transitions: StatusMove[];
    /** Whether it may be deleted from where it stands. */
    can_delete: boolean;
};

/**
 * One partner storefront, for the staff who administer it (§16.3, §16.4), in
 * four parts inside the same menu as the partner's own pages (2026-12-18): how
 * it is doing and connected, its domain and hosting, its store's address and
 * token, and its status and history.
 *
 * Only the moves the status map allows from where it stands are offered, so the
 * screen cannot put up a button the action would refuse. Every move needs a
 * reason: a storefront going dark is something its owner will ask about.
 */
export default function AdminWebsiteShow({
    website,
    can,
    transitions,
    can_delete: canDelete,
}: Props) {
    const { t, locale } = useTranslation();
    const section = useAdminSection();
    const [deleting, setDeleting] = useState(false);

    return (
        <>
            <Head title={website.name} />

            <WebsiteWorkspace
                website={website}
                scope="admin"
                current={section}
                canManage={can.administer}
            >
                <PageHeader
                    title={t(`website.menu.${section}`)}
                    // The website's orders are the platform's order list,
                    // filtered to it: kept here now the overview is gone.
                    actions={
                        can.view_orders && (
                            <Button size="sm" variant="outline" asChild>
                                <Link
                                    href={adminOrders({
                                        query: {
                                            website: website.id,
                                            source: 'website',
                                        },
                                    })}
                                >
                                    <ShoppingBag aria-hidden="true" />
                                    {t('website.admin.manage_orders')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {section === 'history' && (
                    <>
                        {can.administer && (
                            <WebsiteStatusMover
                                websiteId={website.id}
                                websiteName={website.name}
                                status={website.status}
                                statusLabel={website.status_label}
                                maintenanceMessage={
                                    website.lifecycle.maintenance_message
                                }
                                moves={transitions}
                            />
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
                                                            {entry.changed_by
                                                                ? ` · ${entry.changed_by}`
                                                                : ''}
                                                        </span>
                                                    </div>
                                                    {/* The default "No reason given." says nothing: left out. */}
                                                    {entry.reason &&
                                                        entry.reason !==
                                                            t(
                                                                'reasons.not_given',
                                                            ) && (
                                                            <p className="text-sm">
                                                                {entry.reason}
                                                            </p>
                                                        )}
                                                    {entry.internal_note && (
                                                        <p className="text-muted-foreground text-xs">
                                                            {
                                                                entry.internal_note
                                                            }
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>

                        {can.administer && canDelete && (
                            <SectionCard
                                tone="destructive"
                                title={t('website.admin.delete_title')}
                                actionsInline
                                actions={
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="destructive"
                                        onClick={() => setDeleting(true)}
                                        data-test="website-delete-open"
                                    >
                                        <Trash2 aria-hidden="true" />
                                        {t('website.admin.delete_submit')}
                                    </Button>
                                }
                            >
                                <p className="text-sm">
                                    {t('website.admin.delete_hint')}
                                </p>
                            </SectionCard>
                        )}

                        {deleting && (
                            <DeleteWebsiteDialog
                                websiteId={website.id}
                                websiteName={website.name}
                                onClose={() => setDeleting(false)}
                            />
                        )}
                    </>
                )}
            </WebsiteWorkspace>
        </>
    );
}

/**
 * Deleting is closing: the website's records stay, its slot is freed. Asked
 * for why, then once more before it goes.
 */
function DeleteWebsiteDialog({
    websiteId,
    websiteName,
    onClose,
}: {
    websiteId: string;
    websiteName: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('website.admin.delete_title')}</DialogTitle>
                    <DialogDescription>{websiteName}</DialogDescription>
                </DialogHeader>

                <Form
                    {...WebsiteController.destroy.form(websiteId)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="website-delete-reason">
                                    {t('website.admin.delete_reason')}
                                </Label>
                                <ReasonTextarea
                                    context="website_delete"
                                    id="website-delete-reason"
                                    name="reason"
                                    rows={2}
                                    required
                                    minLength={10}
                                    maxLength={500}
                                />
                                <InputError message={errors.reason} />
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
                                <ConfirmButton
                                    type="submit"
                                    variant="destructive"
                                    disabled={processing}
                                    data-test="website-delete-submit"
                                    confirm={{
                                        description: t(
                                            'website.admin.delete_confirm',
                                        ),
                                        confirmLabel: t(
                                            'website.admin.delete_submit',
                                        ),
                                    }}
                                >
                                    {processing && <Spinner />}
                                    {t('website.admin.delete_submit')}
                                </ConfirmButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

AdminWebsiteShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_websites',
            href: index(),
        },
    ],
};
