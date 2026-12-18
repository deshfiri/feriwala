import { Form, Head, Link } from '@inertiajs/react';
import { Plus, ShoppingBag } from 'lucide-react';
import { useRef, type MouseEvent } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import { websiteStatusTone } from '@/lib/website';
import { index as adminOrders } from '@/routes/admin/orders';
import { index } from '@/routes/admin/websites';
import { useAdminSection } from '@/lib/website-sections';
import type { WebsiteDetail } from '@/types/website';
import NativeSelect from '@/components/forms/native-select';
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
    transitions: { value: string; label: string }[];
    /** Whether it may be deleted from where it stands. */
    can_delete: boolean;
};

/** Moves that take a storefront offline or end it: each is asked about first. */
const NEGATIVE_WEBSITE_STATUSES = [
    'temporarily_disabled',
    'package_expired',
    'suspended',
    'maintenance',
    'closed',
];

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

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
    const confirm = useConfirm();
    const statusMoveConfirmed = useRef(false);

    /**
     * Asks "Are you sure?" only when the chosen move takes the storefront down
     * — suspended, disabled, expired, in maintenance or closed. A routine move
     * submits straight away, as before.
     */
    const confirmStatusMove = (event: MouseEvent<HTMLButtonElement>) => {
        if (statusMoveConfirmed.current) {
            statusMoveConfirmed.current = false;

            return;
        }

        const button = event.currentTarget;
        const select = button.form?.elements.namedItem('status');

        if (
            !(select instanceof HTMLSelectElement) ||
            !NEGATIVE_WEBSITE_STATUSES.includes(select.value)
        ) {
            return;
        }

        event.preventDefault();

        void confirm({
            description: (
                <>
                    {t('common.confirm.description')}{' '}
                    <span className="text-foreground font-medium">
                        {website.name} →{' '}
                        {select.selectedOptions[0]?.text ?? select.value}
                    </span>
                </>
            ),
            confirmLabel: t('website.admin.move_submit'),
        }).then((yes) => {
            if (yes) {
                statusMoveConfirmed.current = true;
                button.click();
            }
        });
    };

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
                    description={t(`website.pages.${section}`)}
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
                            <SectionCard
                                title={t('website.admin.move_title')}
                                actions={
                                    <span className="text-muted-foreground flex items-center gap-2 text-xs">
                                        {t('website.admin.now')}
                                        <StatusPill
                                            tone={websiteStatusTone(
                                                website.status,
                                            )}
                                            label={website.status_label}
                                        />
                                    </span>
                                }
                            >
                                {transitions.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">
                                        {t('website.admin.no_moves')}
                                    </p>
                                ) : (
                                    <Form
                                        {...WebsiteController.updateStatus.form(
                                            website.id,
                                        )}
                                        options={{ preserveScroll: true }}
                                        className="space-y-4"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                {/* The move and why, side by side. */}
                                                <div className="grid gap-4 md:grid-cols-2">
                                                    <div className="grid content-start gap-2">
                                                        <Label htmlFor="website-status">
                                                            {t(
                                                                'website.admin.move_status',
                                                            )}
                                                        </Label>
                                                        <NativeSelect
                                                            id="website-status"
                                                            name="status"
                                                            required
                                                        >
                                                            {transitions.map(
                                                                (option) => (
                                                                    <option
                                                                        key={
                                                                            option.value
                                                                        }
                                                                        value={
                                                                            option.value
                                                                        }
                                                                    >
                                                                        {
                                                                            option.label
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </NativeSelect>
                                                        <InputError
                                                            message={
                                                                errors.status
                                                            }
                                                        />
                                                    </div>

                                                    <div className="grid content-start gap-2">
                                                        <Label htmlFor="website-reason">
                                                            {t(
                                                                'website.admin.move_reason',
                                                            )}
                                                        </Label>
                                                        <ReasonTextarea
                                                            context="website_status"
                                                            id="website-reason"
                                                            name="reason"
                                                            rows={2}
                                                            required
                                                            minLength={10}
                                                            maxLength={500}
                                                            className={
                                                                controlClass
                                                            }
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.reason
                                                            }
                                                        />
                                                    </div>
                                                </div>

                                                {/* Notes are optional: out of the way until wanted. */}
                                                <details
                                                    className="group"
                                                    open={Boolean(
                                                        errors.internal_note ||
                                                        errors.public_note,
                                                    )}
                                                >
                                                    <summary className="text-muted-foreground hover:text-foreground inline-flex cursor-pointer list-none items-center gap-1.5 text-sm font-medium">
                                                        <Plus
                                                            aria-hidden="true"
                                                            className="size-4 transition-transform duration-300 group-open:rotate-45"
                                                        />
                                                        {t(
                                                            'website.admin.add_notes',
                                                        )}
                                                    </summary>
                                                    <div className="mt-3 grid gap-4 md:grid-cols-2">
                                                        <div className="grid gap-2">
                                                            <Label htmlFor="website-internal-note">
                                                                {t(
                                                                    'website.admin.move_internal_note',
                                                                )}
                                                            </Label>
                                                            <textarea
                                                                id="website-internal-note"
                                                                name="internal_note"
                                                                rows={2}
                                                                maxLength={1000}
                                                                className={
                                                                    controlClass
                                                                }
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors.internal_note
                                                                }
                                                            />
                                                        </div>
                                                        <div className="grid gap-2">
                                                            <Label htmlFor="website-public-note">
                                                                {t(
                                                                    'website.admin.move_public_note',
                                                                )}
                                                            </Label>
                                                            <textarea
                                                                id="website-public-note"
                                                                name="public_note"
                                                                rows={2}
                                                                maxLength={1000}
                                                                className={
                                                                    controlClass
                                                                }
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors.public_note
                                                                }
                                                            />
                                                        </div>
                                                    </div>
                                                </details>

                                                <div className="flex justify-end border-t pt-4">
                                                    <Button
                                                        type="submit"
                                                        disabled={processing}
                                                        onClick={
                                                            confirmStatusMove
                                                        }
                                                    >
                                                        {processing && (
                                                            <Spinner />
                                                        )}
                                                        {t(
                                                            'website.admin.move_submit',
                                                        )}
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </Form>
                                )}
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
                                description={t('website.admin.delete_hint')}
                            >
                                <Form
                                    {...WebsiteController.destroy.form(
                                        website.id,
                                    )}
                                    className="grid gap-4 md:grid-cols-[minmax(0,1fr)_auto] md:items-end"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <div className="grid gap-2">
                                                <Label htmlFor="website-delete-reason">
                                                    {t(
                                                        'website.admin.delete_reason',
                                                    )}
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
                                                <InputError
                                                    message={errors.reason}
                                                />
                                            </div>

                                            {/* Asked before the visit starts: the confirmation is the click. */}
                                            <ConfirmButton
                                                type="submit"
                                                variant="destructive"
                                                disabled={processing}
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
                                                {t(
                                                    'website.admin.delete_submit',
                                                )}
                                            </ConfirmButton>
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        )}
                    </>
                )}
            </WebsiteWorkspace>
        </>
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
