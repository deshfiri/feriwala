import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Hourglass,
    Pencil,
    Repeat,
    TicketPercent,
    UserPlus,
    Wallet,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import CouponForm, {
    type CouponChoices,
    type CouponRow,
} from '@/components/coupon-form';
import DataTable from '@/components/data-table/data-table';
import DetailList, { DetailItem } from '@/components/detail-list';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PartnerPicker, { type PartnerOption } from '@/components/partner-picker';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { Column, Paginator } from '@/types';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import { COUPON_TONES, couponDay as day } from '@/lib/coupons';

type Use = {
    id: string;
    partner: PartnerOption;
    payment: { reference: string; url: string } | null;
    status: 'reserved' | 'redeemed' | 'released' | 'returned';
    method: 'manual' | 'automatic' | 'assigned';
    amount: Money;
    requested: Money | null;
    version: number | null;
    at: string | null;
};

type Assignment = {
    id: string;
    partner: PartnerOption;
    uses: number;
    uses_allowed: number | null;
    expires_at: string | null;
    note: string | null;
    by: string | null;
    at: string | null;
    state: 'live' | 'ended' | 'revoked';
};

type HistoryEntry = {
    id: string;
    event: string;
    label: string;
    by: string | null;
    partner: string | null;
    amount: Money | null;
    version: number | null;
    at: string | null;
};

type Props = {
    coupon: CouponRow;
    figures: { uses: number; given: Money; held: Money; left: Money | null };
    uses: Paginator<Use>;
    assignments: Assignment[];
    history: HistoryEntry[];
    choices: CouponChoices;
    can: { create: boolean; edit: boolean; archive: boolean; assign: boolean };
};

const USE_TONES: Record<Use['status'], StatusTone> = {
    reserved: 'info',
    redeemed: 'success',
    released: 'neutral',
    returned: 'warning',
};

const ASSIGNMENT_TONES: Record<Assignment['state'], StatusTone> = {
    live: 'success',
    ended: 'neutral',
    revoked: 'neutral',
};

/**
 * One coupon (D124): where it stands, its terms, the partners staff gave it
 * to, every use with the payment it came off, and its history.
 */
export default function CouponShow({
    coupon,
    figures,
    uses,
    assignments,
    history,
    choices,
    can,
}: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [editing, setEditing] = useState(false);
    const [assigning, setAssigning] = useState(false);
    const back = {
        href: CouponController.index.url({ query: { module: coupon.module } }),
        label: t('billing.package_coupons.title'),
    };

    const archive = async () => {
        if (coupon.archived) {
            router.post(
                CouponController.restore.url(coupon.id),
                {},
                { preserveScroll: true },
            );

            return;
        }

        if (
            await confirm({
                title: t('billing.package_coupons.archive_confirm.title', {
                    code: coupon.code,
                }),
                description: t('billing.package_coupons.archive_confirm.body'),
                confirmLabel: t(
                    'billing.package_coupons.archive_confirm.confirm',
                ),
            })
        ) {
            router.post(
                CouponController.archive.url(coupon.id),
                {},
                { preserveScroll: true },
            );
        }
    };

    const revoke = async (assignment: Assignment) => {
        if (
            await confirm({
                title: t('billing.package_coupons.assign.revoke_title', {
                    code: coupon.code,
                    partner: assignment.partner.label,
                }),
                description: t('billing.package_coupons.assign.revoke_body'),
                confirmLabel: t('billing.package_coupons.assign.revoke'),
            })
        ) {
            router.delete(
                CouponController.revoke.url({
                    coupon: coupon.id,
                    assignment: assignment.id,
                }),
                { preserveScroll: true },
            );
        }
    };

    if (editing) {
        return (
            <>
                <Head title={coupon.code} />
                <PageContainer>
                    <PageHeader
                        title={t('billing.package_coupons.edit')}
                        back={back}
                    />
                    <CouponForm
                        module={coupon.module}
                        coupon={coupon}
                        choices={choices}
                        onDone={() => setEditing(false)}
                    />
                </PageContainer>
            </>
        );
    }

    const scope =
        choices.scopes.find((one) => one.value === coupon.applies_to)?.label ??
        coupon.applies_to;
    const audience =
        choices.audiences.find((one) => one.value === coupon.audience)?.label ??
        coupon.audience;
    const overLimit =
        choices.over_limits.find((one) => one.value === coupon.over_limit)
            ?.label ?? coupon.over_limit;
    const none = (key: string) => (
        <span className="text-muted-foreground">
            {t(`billing.package_coupons.empty_limit.${key}`)}
        </span>
    );
    const names = (partners: PartnerOption[], empty: string) =>
        partners.length === 0
            ? none(empty)
            : partners.map((partner) => partner.label).join(', ');

    const useColumns: Column<Use>[] = [
        {
            key: 'partner',
            header: t('billing.package_coupons.show.column.partner'),
            priority: 'primary',
            cell: (use) => use.partner.label,
        },
        {
            key: 'payment',
            header: t('billing.package_coupons.show.column.payment'),
            cell: (use) =>
                use.payment ? (
                    <Link
                        href={use.payment.url}
                        className="font-mono text-xs hover:underline"
                    >
                        {use.payment.reference}
                    </Link>
                ) : (
                    '—'
                ),
        },
        {
            key: 'amount',
            header: t('billing.package_coupons.show.column.amount'),
            align: 'end',
            cell: (use) => (
                <span className="tabular-nums">
                    {use.amount.formatted}
                    {use.requested && (
                        <span className="text-muted-foreground block text-xs">
                            {t('billing.package_coupons.show.asked', {
                                amount: use.requested.formatted,
                            })}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'method',
            header: t('billing.package_coupons.show.column.how'),
            priority: 'tertiary',
            cell: (use) => t(`billing.package_coupons.method.${use.method}`),
        },
        {
            key: 'status',
            header: t('billing.package_coupons.show.column.status'),
            cell: (use) => (
                <StatusPill
                    tone={USE_TONES[use.status]}
                    label={t(
                        `billing.package_coupons.use_status.${use.status}`,
                    )}
                />
            ),
        },
        {
            key: 'at',
            header: t('billing.package_coupons.show.column.when'),
            priority: 'tertiary',
            cell: (use) => (use.at ? day(use.at) : '—'),
        },
    ];

    return (
        <>
            <Head title={coupon.code} />

            <PageContainer>
                <PageHeader
                    title={coupon.code}
                    description={
                        coupon.name !== coupon.code ? coupon.name : undefined
                    }
                    back={back}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <StatusPill
                                tone={COUPON_TONES[coupon.state]}
                                label={t(
                                    `billing.package_coupons.state.${coupon.state}`,
                                )}
                            />
                            {can.archive && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => void archive()}
                                >
                                    {coupon.archived ? (
                                        <ArchiveRestore aria-hidden="true" />
                                    ) : (
                                        <Archive aria-hidden="true" />
                                    )}
                                    {t(
                                        coupon.archived
                                            ? 'billing.package_coupons.restore'
                                            : 'billing.package_coupons.archive',
                                    )}
                                </Button>
                            )}
                            {can.edit && !coupon.archived && (
                                <Button
                                    size="sm"
                                    onClick={() => setEditing(true)}
                                    data-test="coupon-edit"
                                >
                                    <Pencil aria-hidden="true" />
                                    {t('billing.package_coupons.edit')}
                                </Button>
                            )}
                        </div>
                    }
                />

                <StatCardGrid>
                    <StatCard
                        label={t('billing.package_coupons.show.figures.uses')}
                        value={
                            coupon.usage_limit === null
                                ? figures.uses
                                : `${figures.uses} / ${coupon.usage_limit}`
                        }
                        icon={Repeat}
                        tone="info"
                    />
                    <StatCard
                        label={t('billing.package_coupons.show.figures.given')}
                        value={figures.given.formatted}
                        icon={Wallet}
                        tone="brand"
                    />
                    <StatCard
                        label={t('billing.package_coupons.show.figures.held')}
                        value={figures.held.formatted}
                        icon={Hourglass}
                        tone="neutral"
                    />
                    <StatCard
                        label={t('billing.package_coupons.show.figures.left')}
                        value={
                            figures.left?.formatted ??
                            t('billing.package_coupons.no_budget')
                        }
                        icon={TicketPercent}
                        tone="success"
                    />
                </StatCardGrid>

                <div className="grid items-start gap-4 lg:grid-cols-2 lg:gap-6">
                    <SectionCard
                        title={t('billing.package_coupons.show.terms')}
                        badge={
                            <StatusPill
                                tone="neutral"
                                label={t('billing.package_coupons.version', {
                                    version: String(coupon.version),
                                })}
                            />
                        }
                    >
                        <DetailList>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.column.value',
                                )}
                            >
                                {coupon.type === 'percent'
                                    ? `${coupon.percent_off}%`
                                    : coupon.amount_off?.formatted}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.applies_to',
                                )}
                            >
                                {scope}
                            </DetailItem>
                            {coupon.module === 'package' && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'billing.package_coupons.field.purchases',
                                        )}
                                    >
                                        {coupon.purchases
                                            .map(
                                                (one) =>
                                                    choices.purchases.find(
                                                        (option) =>
                                                            option.value ===
                                                            one,
                                                    )?.label ?? one,
                                            )
                                            .join(', ')}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.package_coupons.field.included_packages',
                                        )}
                                    >
                                        {coupon.included_packages.length > 0
                                            ? coupon.included_packages
                                                  .map((one) => one.label)
                                                  .join(', ')
                                            : none('packages')}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'billing.package_coupons.field.excluded_packages',
                                        )}
                                    >
                                        {coupon.excluded_packages.length > 0
                                            ? coupon.excluded_packages
                                                  .map((one) => one.label)
                                                  .join(', ')
                                            : none('excluded_packages')}
                                    </DetailItem>
                                </>
                            )}
                            {coupon.module === 'wholesale' && (
                                <>
                                    {(
                                        [
                                            ['included_products', 'products'],
                                            ['excluded_products', 'none'],
                                            [
                                                'included_categories',
                                                'categories',
                                            ],
                                            ['excluded_categories', 'none'],
                                        ] as const
                                    ).map(([field, empty]) => (
                                        <DetailItem
                                            key={field}
                                            label={t(
                                                `billing.package_coupons.field.${field}`,
                                            )}
                                        >
                                            {coupon[field].length > 0
                                                ? coupon[field]
                                                      .map((one) => one.label)
                                                      .join(', ')
                                                : none(empty)}
                                        </DetailItem>
                                    ))}
                                    <DetailItem
                                        label={t(
                                            'billing.package_coupons.field.minimum_quantity',
                                        )}
                                    >
                                        {coupon.minimum_quantity ??
                                            none('pieces')}
                                    </DetailItem>
                                </>
                            )}
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.automatic',
                                )}
                            >
                                {coupon.automatic
                                    ? `${t('common.yes')} · ${t('billing.package_coupons.field.priority')} ${coupon.priority}`
                                    : t('common.no')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.audience',
                                )}
                            >
                                {audience}
                                {coupon.assigned_only && (
                                    <span className="text-muted-foreground block text-xs">
                                        {t(
                                            'billing.package_coupons.field.assigned_only',
                                        )}
                                    </span>
                                )}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.included_partners',
                                )}
                            >
                                {names(coupon.included_partners, 'partners')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.excluded_partners',
                                )}
                            >
                                {names(coupon.excluded_partners, 'excluded')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.budget_total',
                                )}
                            >
                                {coupon.budget_total?.formatted ??
                                    none('budget')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.budget_daily',
                                )}
                            >
                                {coupon.budget_daily?.formatted ??
                                    none('budget')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.budget_per_partner',
                                )}
                            >
                                {coupon.budget_per_partner?.formatted ??
                                    none('budget')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.over_limit',
                                )}
                            >
                                {overLimit}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.min_spend',
                                )}
                            >
                                {coupon.min_spend?.formatted ?? none('minimum')}
                            </DetailItem>
                            {coupon.type === 'percent' && (
                                <DetailItem
                                    label={t(
                                        'billing.package_coupons.field.max_discount',
                                    )}
                                >
                                    {coupon.max_discount?.formatted ??
                                        none('maximum')}
                                </DetailItem>
                            )}
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.per_partner',
                                )}
                            >
                                {coupon.per_partner ?? none('uses')}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.give_back',
                                )}
                            >
                                {t(
                                    coupon.give_back_on_refund
                                        ? 'common.yes'
                                        : 'common.no',
                                )}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.starts_at',
                                )}
                            >
                                {day(coupon.starts_at)}
                            </DetailItem>
                            <DetailItem
                                label={t(
                                    'billing.package_coupons.field.expires_at',
                                )}
                            >
                                {coupon.expires_at
                                    ? day(coupon.expires_at)
                                    : none('end')}
                            </DetailItem>
                            {coupon.description && (
                                <DetailItem
                                    span
                                    label={t(
                                        'billing.package_coupons.field.description',
                                    )}
                                >
                                    {coupon.description}
                                </DetailItem>
                            )}
                        </DetailList>
                    </SectionCard>

                    <SectionCard
                        title={t('billing.package_coupons.show.given_to')}
                        actions={
                            can.assign ? (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setAssigning(true)}
                                    data-test="coupon-assign"
                                >
                                    <UserPlus aria-hidden="true" />
                                    {t('billing.package_coupons.assign.button')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {assignments.length === 0 ? (
                            <p className="text-muted-foreground text-sm">
                                {t('billing.package_coupons.show.not_given')}
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {assignments.map((assignment) => (
                                    <li
                                        key={assignment.id}
                                        className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium">
                                                {assignment.partner.label}
                                            </p>
                                            <p className="text-muted-foreground text-xs tabular-nums">
                                                {assignment.uses_allowed ===
                                                null
                                                    ? assignment.uses
                                                    : `${assignment.uses} / ${assignment.uses_allowed}`}{' '}
                                                ·{' '}
                                                {assignment.expires_at
                                                    ? day(assignment.expires_at)
                                                    : t(
                                                          'billing.package_coupons.empty_limit.end',
                                                      )}
                                            </p>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-2">
                                            <StatusPill
                                                tone={
                                                    ASSIGNMENT_TONES[
                                                        assignment.state
                                                    ]
                                                }
                                                label={t(
                                                    `billing.package_coupons.assignment_state.${assignment.state}`,
                                                )}
                                            />
                                            {can.assign &&
                                                assignment.state !==
                                                    'revoked' && (
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        onClick={() =>
                                                            void revoke(
                                                                assignment,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'billing.package_coupons.assign.revoke',
                                                        )}
                                                    </Button>
                                                )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                </div>

                <DataTable
                    columns={useColumns}
                    paginator={uses}
                    rowKey={(use) => use.id}
                    caption={t('billing.package_coupons.show.uses')}
                    searchable={false}
                    onlyReload={['uses']}
                    emptyState={
                        <EmptyState
                            icon={TicketPercent}
                            title={t('billing.package_coupons.show.no_uses')}
                        />
                    }
                />

                <SectionCard title={t('billing.package_coupons.show.history')}>
                    {history.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('billing.package_coupons.show.no_history')}
                        </p>
                    ) : (
                        <ol className="divide-y">
                            {history.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="flex items-baseline justify-between gap-3 py-2 text-sm first:pt-0 last:pb-0"
                                >
                                    <span className="min-w-0">
                                        <span className="font-medium">
                                            {entry.label}
                                        </span>
                                        {entry.version !== null &&
                                            entry.event === 'changed' && (
                                                <>
                                                    {' · '}
                                                    {t(
                                                        'billing.package_coupons.version',
                                                        {
                                                            version: String(
                                                                entry.version,
                                                            ),
                                                        },
                                                    )}
                                                </>
                                            )}
                                        {entry.partner && (
                                            <> · {entry.partner}</>
                                        )}
                                        {entry.amount && (
                                            <span className="tabular-nums">
                                                {' · '}
                                                {entry.amount.formatted}
                                            </span>
                                        )}
                                        {entry.by && (
                                            <span className="text-muted-foreground">
                                                {' · '}
                                                {t(
                                                    'billing.package_coupons.show.by',
                                                    { name: entry.by },
                                                )}
                                            </span>
                                        )}
                                    </span>
                                    <span className="text-muted-foreground shrink-0 text-xs">
                                        {entry.at ? moment(entry.at) : ''}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    )}
                </SectionCard>
            </PageContainer>

            <AssignDialog
                open={assigning}
                onClose={() => setAssigning(false)}
                coupon={coupon}
                partners={choices.partners}
            />
        </>
    );
}

/** Give the coupon to chosen partners, with an end and uses of their own. */
function AssignDialog({
    open,
    onClose,
    coupon,
    partners,
}: {
    open: boolean;
    onClose: () => void;
    coupon: CouponRow;
    partners: PartnerOption[];
}) {
    const { t } = useTranslation();
    const form = useForm({
        partners: [] as string[],
        uses_allowed: '',
        expires_at: '',
        note: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(CouponController.assign.url(coupon.id), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('billing.package_coupons.assign.title', {
                            code: coupon.code,
                        })}
                    </DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    <FormField
                        label={t('billing.package_coupons.assign.partners')}
                        error={form.errors.partners}
                        required
                    >
                        {(props) => (
                            <PartnerPicker
                                id={props.id}
                                invalid={Boolean(form.errors.partners)}
                                partners={partners}
                                value={form.data.partners}
                                onChange={(value) =>
                                    form.setData('partners', value)
                                }
                                placeholder={t(
                                    'billing.package_coupons.assign.pick',
                                )}
                            />
                        )}
                    </FormField>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label={t(
                                'billing.package_coupons.assign.uses_allowed',
                            )}
                            error={form.errors.uses_allowed}
                        >
                            {(props) => (
                                <Input
                                    {...props}
                                    type="number"
                                    min={1}
                                    value={form.data.uses_allowed}
                                    placeholder={
                                        coupon.per_partner === null
                                            ? t(
                                                  'billing.package_coupons.empty_limit.uses',
                                              )
                                            : String(coupon.per_partner)
                                    }
                                    onChange={(event) =>
                                        form.setData(
                                            'uses_allowed',
                                            event.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t(
                                'billing.package_coupons.assign.expires_at',
                            )}
                            error={form.errors.expires_at}
                        >
                            {(props) => (
                                <DateField
                                    {...props}
                                    time
                                    end
                                    value={form.data.expires_at}
                                    onChange={(value) =>
                                        form.setData('expires_at', value)
                                    }
                                />
                            )}
                        </FormField>
                    </div>
                    <FormField
                        label={t('billing.package_coupons.assign.note')}
                        error={form.errors.note}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                maxLength={500}
                                value={form.data.note}
                                placeholder={t(
                                    'billing.package_coupons.optional',
                                )}
                                onChange={(event) =>
                                    form.setData('note', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={form.processing}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                form.data.partners.length === 0
                            }
                        >
                            {form.processing && (
                                <Spinner className="size-3.5" />
                            )}
                            {t('billing.package_coupons.assign.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function moment(value: string): string {
    return new Date(value).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}
