import { Head, router } from '@inertiajs/react';
import {
    Archive,
    Copy,
    Package as PackageIcon,
    Pencil,
    Plus,
} from '@/components/icons';
import PackageController from '@/actions/App/Http/Controllers/Admin/PackageController';
import ConfirmButton from '@/components/confirm/confirm-button';
import { useCouponDrawer } from '@/components/coupons/coupon-form-sidebar';
import MoneyAmount from '@/components/money-amount';
import { OfferBadge, RegularPrice } from '@/components/packages/package-offer';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import PermissionDeniedState from '@/components/states/permission-denied-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { PackageFeatureDefinition, PackageRow } from '@/types';
import PackageForm from './package-form';

type Props = {
    packages: PackageRow[];
    features: PackageFeatureDefinition[];
    charge_types: string[];
    frequencies: string[];
    can: { create: boolean };
};

/**
 * The package catalogue (§8.1).
 *
 * Archived plans stay listed rather than disappearing. A subscription, a
 * payment and an invoice all name the package they were for, so "which plan was
 * this account on in March" has to stay answerable — a catalogue that quietly
 * drops retired plans is one where it is not.
 *
 * Where a package cannot be archived, **the reason is on the row** rather than
 * behind the button. A guard an administrator only meets on submit is one they
 * meet after writing a change they now have to undo.
 */
export default function AdminPackages({
    packages,
    features,
    charge_types: chargeTypes,
    frequencies,
    can,
}: Props) {
    const { t } = useTranslation();
    // One side panel for making and changing a package (D136); a fresh form
    // each time it opens.
    const drawer = useCouponDrawer<{ row: PackageRow | null }>();
    const create = () => drawer.show({ row: null });

    const live = packages.filter((row) => !row.is_archived);
    const archived = packages.filter((row) => row.is_archived);

    if (!can.create && packages.length === 0) {
        return (
            <>
                <Head title={t('package.title')} />
                <PageContainer>
                    <PermissionDeniedState
                        title={t('package.forbidden_title')}
                        description={t('package.forbidden_description')}
                    />
                </PageContainer>
            </>
        );
    }

    return (
        <>
            <Head title={t('package.title')} />

            <PageContainer>
                <PageHeader
                    title={t('package.title')}
                    actions={
                        can.create ? (
                            <Button size="sm" onClick={create}>
                                <Plus className="size-4" />
                                {t('package.add')}
                            </Button>
                        ) : undefined
                    }
                />

                {live.length === 0 ? (
                    <EmptyState
                        icon={PackageIcon}
                        title={t('package.empty_title')}
                        description={t('package.empty_description')}
                        action={
                            can.create ? (
                                <Button size="sm" onClick={create}>
                                    <Plus className="size-4" />
                                    {t('package.add')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <ul className="bg-card divide-border divide-y rounded-xl border">
                        {live.map((row) => (
                            <PackageCard
                                key={row.id}
                                row={row}
                                onEdit={() => drawer.show({ row })}
                                canCopy={can.create}
                            />
                        ))}
                    </ul>
                )}

                {archived.length > 0 && (
                    <section className="space-y-3">
                        <div>
                            <h2 className="font-medium">
                                {t('package.archived_heading')}
                            </h2>
                        </div>

                        <ul className="bg-card divide-border divide-y rounded-xl border">
                            {archived.map((row) => (
                                <PackageCard key={row.id} row={row} />
                            ))}
                        </ul>
                    </section>
                )}
            </PageContainer>

            {drawer.target !== null && (
                <PackageForm
                    key={drawer.key}
                    open={drawer.open}
                    onClose={drawer.hide}
                    row={drawer.target.row}
                    packages={live.map((one) => ({
                        slug: one.id,
                        name: one.name,
                    }))}
                    features={features}
                    chargeTypes={chargeTypes}
                    frequencies={frequencies}
                />
            )}
        </>
    );
}

function PackageCard({
    row,
    onEdit,
    canCopy = false,
}: {
    row: PackageRow;
    onEdit?: () => void;
    canCopy?: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();

    const blockers = [
        ...(row.blockers.kyc_requirements?.length
            ? [
                  t('package.blockers.kyc', {
                      names: row.blockers.kyc_requirements.join(', '),
                  }),
              ]
            : []),
        ...(row.blockers.subscriptions?.length
            ? [
                  t('package.blockers.subscriptions', {
                      count: row.blockers.subscriptions[0],
                  }),
              ]
            : []),
    ];

    return (
        <li className="flex flex-col gap-3 p-4 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1 lg:min-w-80 lg:flex-1">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
                    <span>
                        {row.name}
                        <span className="text-muted-foreground font-normal">
                            {' · '}
                            {row.id}
                        </span>
                    </span>
                    {row.badge && (
                        <span className="bg-brand text-brand-foreground rounded-full px-2 py-0.5 text-xs font-semibold tracking-wide uppercase">
                            {row.badge}
                        </span>
                    )}
                </p>

                {row.short_description && (
                    <p className="text-muted-foreground text-sm">
                        {row.short_description}
                    </p>
                )}

                <p className="text-muted-foreground flex flex-col gap-0.5 text-xs sm:flex-row sm:flex-wrap sm:gap-x-3 sm:gap-y-0">
                    <span>
                        {t('package.meta.fee')}:{' '}
                        {/* Rendered, never computed, in the browser (§36.1). */}
                        {row.offer?.status === 'active' &&
                        row.offer.registration ? (
                            <RegularPrice amount={row.fee} />
                        ) : (
                            <MoneyAmount amount={row.fee} direction="credit" />
                        )}
                    </span>
                    <span>
                        {row.validity_days
                            ? t('package.meta.validity', {
                                  days: row.validity_days,
                              })
                            : t('package.meta.no_expiry')}
                    </span>
                    <span>
                        {t('package.meta.subscriptions', {
                            count: row.subscriptions_count,
                        })}
                    </span>
                </p>

                {row.offer && (
                    <p
                        className="text-muted-foreground flex flex-wrap items-center gap-x-2 gap-y-1 text-xs"
                        data-test={`offer-${row.id}`}
                    >
                        {row.offer.registration?.price && (
                            <span>
                                {t('package.offer.price')}:{' '}
                                <MoneyAmount
                                    amount={row.offer.registration.price}
                                    direction={
                                        row.offer.is_live ? 'credit' : 'neutral'
                                    }
                                />
                            </span>
                        )}
                        {row.offer.is_live && row.offer.registration && (
                            <OfferBadge
                                percent={
                                    row.offer.registration.percent_off ?? 0
                                }
                            />
                        )}
                        {row.offer.upgrade && (
                            <span>
                                {t('package.offer.for.upgrade')}:{' '}
                                {row.offer.upgrade.label}
                            </span>
                        )}
                        <StatusPill
                            tone={row.offer.status_tone}
                            label={t('package.offer.status', {
                                status: row.offer.status_label,
                            })}
                        />
                        {row.offer.status === 'scheduled' && (
                            <span>
                                {t('package.offer.from', {
                                    date: row.offer.starts_label ?? '',
                                })}
                            </span>
                        )}
                        {row.offer.is_live && row.offer.ends_label && (
                            <span>
                                {t('package.offer.ends', {
                                    date: row.offer.ends_label,
                                })}
                            </span>
                        )}
                    </p>
                )}

                {blockers.length > 0 && (
                    <div className="text-muted-foreground space-y-0.5 text-xs">
                        <p className="font-medium">
                            {t('package.blockers.heading')}
                        </p>
                        {blockers.map((line, index) => (
                            <p key={index}>{line}</p>
                        ))}
                        <p>{t('package.blockers.help')}</p>
                    </div>
                )}
            </div>

            <div className="flex flex-wrap items-center gap-1.5 lg:justify-end">
                <StatusPill
                    tone={
                        row.is_archived
                            ? 'neutral'
                            : row.is_active
                              ? 'success'
                              : 'warning'
                    }
                    label={
                        row.is_archived
                            ? t('package.state.archived')
                            : row.is_active
                              ? t('package.state.active')
                              : t('package.state.paused')
                    }
                />

                {!row.is_archived && (
                    <StatusPill
                        tone={row.is_public ? 'info' : 'neutral'}
                        label={
                            row.is_public
                                ? t('package.state.public')
                                : t('package.state.private')
                        }
                    />
                )}

                <div className="flex items-center gap-1.5 max-sm:-mx-1 max-sm:basis-full max-sm:flex-wrap max-sm:*:grow sm:contents">
                    {row.can.update && onEdit && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="max-sm:border-input max-sm:border"
                            onClick={onEdit}
                        >
                            <Pencil className="size-4" />
                            {t('package.actions.edit')}
                        </Button>
                    )}

                    {canCopy && !row.is_archived && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="max-sm:border-input max-sm:border"
                            onClick={() =>
                                router.post(
                                    PackageController.copy.url(row.id),
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <Copy className="size-4" />
                            {t('package.actions.copy')}
                        </Button>
                    )}

                    {row.can.update && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="max-sm:border-input max-sm:border"
                            onClick={async () => {
                                if (
                                    row.is_active &&
                                    !(await confirm({
                                        confirmLabel: t(
                                            'package.actions.pause',
                                        ),
                                    }))
                                ) {
                                    return;
                                }

                                router.patch(
                                    PackageController.setActive.url(row.id),
                                    { is_active: !row.is_active },
                                    { preserveScroll: true },
                                );
                            }}
                        >
                            {row.is_active
                                ? t('package.actions.pause')
                                : t('package.actions.resume')}
                        </Button>
                    )}

                    {/*
                     * Offered only when nothing stands in the way. The reason sits
                     * on the row above, so the absence is explained rather than
                     * mysterious.
                     */}
                    {row.can.archive && blockers.length === 0 && (
                        <ConfirmButton
                            variant="ghost"
                            size="sm"
                            className="max-sm:border-input max-sm:border"
                            confirm={{
                                confirmLabel: t('package.actions.archive'),
                            }}
                            onClick={() =>
                                router.post(
                                    PackageController.archive.url(row.id),
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <Archive className="size-4" />
                            {t('package.actions.archive')}
                        </ConfirmButton>
                    )}
                </div>
            </div>
        </li>
    );
}
