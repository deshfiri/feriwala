import { router, useForm } from '@inertiajs/react';
import {
    Coins,
    FolderTree,
    Pencil,
    Percent,
    Plus,
    Receipt,
    Search,
    ShieldCheck,
    Tags,
    Trash2,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import CouponFormSidebar, {
    CouponFormSection,
    CouponSwitchRow,
    CouponTextField,
    useCouponDrawer,
} from '@/components/coupons/coupon-form-sidebar';
import ChoiceGroup from '@/components/forms/choice-group';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PagedList from '@/components/paged-list';
import type { PartnerOption } from '@/components/partner-picker';
import { ProductThumb } from '@/components/product-search-select';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import WebsiteCouponPicker from '@/components/website-coupon-picker';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { matchesSearch } from '@/lib/search';
import { cn } from '@/lib/utils';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import WholesaleProfitRuleController from '@/actions/App/Http/Controllers/Admin/WholesaleProfitRuleController';
import type { CouponChoice } from '@/types/website';

type Figures = {
    minimum_profit: Money | null;
    minimum_profit_percent: string | null;
    operational_cost: Money | null;
    coupons_allowed: boolean;
};

type Override = Figures & {
    id: string;
    target: 'category' | 'product';
    target_id: string | null;
    label: string | null;
    /** A product's BPC and first photo; null for a category. */
    sku?: string | null;
    image?: string | null;
};

export type ProfitProtection = {
    configured: boolean;
    general: Figures | null;
    overrides: Override[];
};

type Editing =
    | { kind: 'general' }
    | { kind: 'override'; override: Override | null };

/**
 * Wholesale profit protection (D124), on the Wholesale coupons tab (owner,
 * 2026-12-26): what every product must still earn after a coupon, as figure
 * cards, and the categories and products with a rule of their own, as rows.
 * Each is changed in the side panel every coupon form uses, a category or a
 * product chosen in the same right-hand panel a coupon's are.
 */
export default function ProfitProtectionPanel({
    protection,
    categories,
    canEdit,
}: {
    protection: ProfitProtection;
    categories: PartnerOption[];
    canEdit: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const drawer = useCouponDrawer<Editing>();
    const general = protection.general;
    const notSet = t('billing.profit_rules.not_set_value');
    const add = () => drawer.show({ kind: 'override', override: null });
    const [query, setQuery] = useState('');
    const [only, setOnly] = useState<Only>('all');
    const shown = protection.overrides.filter(
        (override) =>
            (only === 'all' || override.target === only) &&
            matchesSearch(
                query,
                override.label ?? '',
                override.sku ?? undefined,
            ),
    );

    const remove = async (override: Override) => {
        if (
            await confirm({
                title: t('billing.profit_rules.confirm_remove', {
                    name: override.label ?? '',
                }),
                confirmLabel: t('billing.profit_rules.remove'),
            })
        ) {
            router.delete(
                WholesaleProfitRuleController.destroy.url(override.id),
                { preserveScroll: true },
            );
        }
    };

    return (
        <SectionCard
            title={t('billing.profit_rules.title')}
            description={t('billing.profit_rules.help')}
            actions={
                canEdit ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={add}
                        data-test="profit-add"
                    >
                        <Plus aria-hidden="true" />
                        {t('billing.profit_rules.add')}
                    </Button>
                ) : undefined
            }
            contentClassName="space-y-6"
        >
            {!protection.configured && (
                <Notice
                    tone="warning"
                    title={t('billing.profit_rules.not_set.title')}
                    data-test="profit-not-set"
                >
                    <span className="block">
                        {t('billing.profit_rules.not_set.body')}
                    </span>
                    {canEdit && (
                        <Button
                            size="sm"
                            className="mt-3"
                            onClick={() => drawer.show({ kind: 'general' })}
                            data-test="profit-set-now"
                        >
                            {t('billing.profit_rules.set_now')}
                        </Button>
                    )}
                </Notice>
            )}

            <section className="space-y-3" data-test="profit-general">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-2">
                        <ShieldCheck
                            className="text-brand size-5 shrink-0"
                            aria-hidden="true"
                        />
                        <h3 className="text-base font-semibold">
                            {t('billing.profit_rules.general')}
                        </h3>
                        <StatusPill
                            tone={general ? 'success' : 'warning'}
                            label={
                                general ? t('billing.profit_rules.set') : notSet
                            }
                        />
                    </div>
                    {canEdit && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => drawer.show({ kind: 'general' })}
                            data-test="profit-general-edit"
                        >
                            <Pencil aria-hidden="true" />
                            {t('billing.profit_rules.edit')}
                        </Button>
                    )}
                </div>
                <StatCardGrid className="lg:grid-cols-3">
                    <StatCard
                        label={t('billing.profit_rules.minimum_profit')}
                        value={
                            general?.minimum_profit ? (
                                <MoneyAmount
                                    amount={general.minimum_profit}
                                    size="inherit"
                                />
                            ) : (
                                notSet
                            )
                        }
                        icon={Coins}
                        tone="brand"
                    />
                    <StatCard
                        label={t('billing.profit_rules.minimum_profit_percent')}
                        value={
                            general?.minimum_profit_percent
                                ? `${general.minimum_profit_percent}%`
                                : notSet
                        }
                        icon={Percent}
                        tone="success"
                    />
                    <StatCard
                        label={t('billing.profit_rules.operational_cost')}
                        value={
                            general?.operational_cost ? (
                                <MoneyAmount
                                    amount={general.operational_cost}
                                    size="inherit"
                                />
                            ) : (
                                notSet
                            )
                        }
                        icon={Receipt}
                        tone="warning"
                    />
                </StatCardGrid>
            </section>

            <section className="space-y-3" data-test="profit-overrides">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-2">
                        <h3 className="text-base font-semibold">
                            {t('billing.profit_rules.overrides')}
                        </h3>
                        {protection.overrides.length > 0 && (
                            <StatusPill
                                tone="neutral"
                                label={String(protection.overrides.length)}
                            />
                        )}
                    </div>
                    {protection.overrides.length > SEARCH_FROM && (
                        <div className="grid w-full gap-2 sm:flex sm:w-auto">
                            <div className="relative min-w-0 sm:w-64">
                                <Search
                                    className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                                    aria-hidden="true"
                                />
                                <Input
                                    type="search"
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder={t(
                                        'billing.profit_rules.search',
                                    )}
                                    aria-label={t(
                                        'billing.profit_rules.search',
                                    )}
                                    maxLength={120}
                                    className="pl-9"
                                    data-test="profit-search"
                                />
                            </div>
                            <NativeSelect
                                value={only}
                                onChange={(event) =>
                                    setOnly(event.target.value as Only)
                                }
                                aria-label={t(
                                    'billing.profit_rules.filter.all',
                                )}
                                className="w-full sm:w-auto"
                                data-test="profit-filter"
                            >
                                {(['all', 'category', 'product'] as const).map(
                                    (option) => (
                                        <option key={option} value={option}>
                                            {t(
                                                `billing.profit_rules.filter.${option}`,
                                            )}
                                        </option>
                                    ),
                                )}
                            </NativeSelect>
                        </div>
                    )}
                </div>
                {protection.overrides.length === 0 ? (
                    <EmptyState
                        icon={Tags}
                        title={t('billing.profit_rules.empty_title')}
                        description={t('billing.profit_rules.no_overrides')}
                        action={
                            canEdit ? (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={add}
                                >
                                    <Plus aria-hidden="true" />
                                    {t('billing.profit_rules.add')}
                                </Button>
                            ) : undefined
                        }
                        className="rounded-lg border border-dashed py-8"
                    />
                ) : shown.length === 0 ? (
                    <p className="rounded-lg border px-4 py-6 text-center text-sm">
                        {t('billing.profit_rules.none_found')}
                    </p>
                ) : (
                    <div className="overflow-hidden rounded-lg border">
                        <div
                            aria-hidden="true"
                            className={cn(
                                ROW,
                                'bg-surface-subtle text-muted-foreground text-2xs hidden h-10 border-b font-semibold tracking-wider uppercase sm:grid',
                            )}
                        >
                            <span>{t('billing.profit_rules.column.item')}</span>
                            <span>
                                {t(
                                    'billing.profit_rules.column.minimum_profit',
                                )}
                            </span>
                            <span>
                                {t(
                                    'billing.profit_rules.column.minimum_profit_percent',
                                )}
                            </span>
                            <span>
                                {t(
                                    'billing.profit_rules.column.operational_cost',
                                )}
                            </span>
                            <span />
                        </div>
                        <PagedList items={shown} pageKey="profit_page">
                            {(rows) => (
                                <ul className="divide-y">
                                    {rows.map((override) => (
                                        <OverrideRow
                                            key={override.id}
                                            override={override}
                                            canEdit={canEdit}
                                            onEdit={() =>
                                                drawer.show({
                                                    kind: 'override',
                                                    override,
                                                })
                                            }
                                            onRemove={() =>
                                                void remove(override)
                                            }
                                        />
                                    ))}
                                </ul>
                            )}
                        </PagedList>
                    </div>
                )}
            </section>

            {drawer.target !== null && (
                <RuleForm
                    key={drawer.key}
                    open={drawer.open}
                    editing={drawer.target}
                    general={general}
                    categories={categories}
                    onClose={drawer.hide}
                />
            )}
        </SectionCard>
    );
}

/** One line a rule, sharing its columns with the heading above the list. */
const ROW =
    'grid items-center gap-x-4 gap-y-2 px-3 sm:grid-cols-[minmax(0,1fr)_8.5rem_8.5rem_8.5rem_5rem]';

/** Past this many own rules, the list can be searched and filtered. */
const SEARCH_FROM = 5;

type Only = 'all' | 'category' | 'product';

/** A category's or a product's own rule on one line: what it is, its figures, its buttons. */
function OverrideRow({
    override,
    canEdit,
    onEdit,
    onRemove,
}: {
    override: Override;
    canEdit: boolean;
    onEdit: () => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const same = t('billing.profit_rules.column.same');
    const product = override.target === 'product';
    const actions = canEdit ? (
        <>
            <Button
                size="icon"
                variant="ghost"
                className="size-8"
                aria-label={t('billing.profit_rules.edit_title', {
                    name: override.label ?? '',
                })}
                onClick={onEdit}
                data-test="profit-override-edit"
            >
                <Pencil aria-hidden="true" />
            </Button>
            <Button
                size="icon"
                variant="ghost"
                className="text-muted-foreground size-8"
                aria-label={t('billing.profit_rules.remove')}
                onClick={onRemove}
            >
                <Trash2 aria-hidden="true" />
            </Button>
        </>
    ) : null;
    const figure = (key: string, value: ReactNode) => (
        <div className="flex items-baseline justify-between gap-3 text-sm sm:block">
            <span className="text-muted-foreground sm:hidden">
                {t(`billing.profit_rules.column.${key}`)}
            </span>
            <span
                className={cn(
                    'tabular-nums',
                    value === null ? 'text-muted-foreground' : 'font-medium',
                )}
            >
                {value ?? same}
            </span>
        </div>
    );

    return (
        <li className={cn(ROW, 'py-2.5')} data-test="profit-override">
            <div className="flex min-w-0 items-center gap-3">
                {product ? (
                    <ProductThumb
                        src={override.image ?? null}
                        label={override.label ?? ''}
                        className="size-9 rounded-lg"
                    />
                ) : (
                    <span
                        aria-hidden="true"
                        className="bg-muted text-muted-foreground flex size-9 shrink-0 items-center justify-center rounded-lg border"
                    >
                        <FolderTree className="size-4" />
                    </span>
                )}
                <span className="min-w-0 flex-1">
                    <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                        <span
                            className="max-w-full truncate font-medium"
                            title={override.label ?? undefined}
                        >
                            {override.label}
                        </span>
                        <StatusPill
                            tone="neutral"
                            label={t(
                                `billing.profit_rules.target.${override.target}`,
                            )}
                        />
                    </span>
                    {product && override.sku && (
                        <span className="text-muted-foreground block truncate font-mono text-xs">
                            {override.sku}
                        </span>
                    )}
                </span>
                {/* On a phone the buttons sit beside the name, not on a line of their own. */}
                <div className="flex shrink-0 gap-1 sm:hidden">{actions}</div>
            </div>

            {override.coupons_allowed ? (
                <>
                    {figure(
                        'minimum_profit',
                        override.minimum_profit ? (
                            <MoneyAmount amount={override.minimum_profit} />
                        ) : null,
                    )}
                    {figure(
                        'minimum_profit_percent',
                        override.minimum_profit_percent
                            ? `${override.minimum_profit_percent}%`
                            : null,
                    )}
                    {figure(
                        'operational_cost',
                        override.operational_cost ? (
                            <MoneyAmount amount={override.operational_cost} />
                        ) : null,
                    )}
                </>
            ) : (
                <div className="sm:col-span-3">
                    <StatusPill
                        tone="warning"
                        label={t('billing.profit_rules.no_coupons')}
                    />
                </div>
            )}

            <div className="hidden justify-end gap-1 sm:flex">{actions}</div>
        </li>
    );
}

/**
 * The rule for all products, or a category's or product's own, in the side
 * panel every coupon form uses: what it covers (a new rule only), whether
 * coupons work on it, and the figures a coupon must leave.
 */
function RuleForm({
    open,
    editing,
    general,
    categories,
    onClose,
}: {
    open: boolean;
    editing: Editing;
    general: Figures | null;
    categories: PartnerOption[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const isGeneral = editing.kind === 'general';
    const existing = editing.kind === 'override' ? editing.override : null;
    const start = isGeneral ? general : existing;
    const form = useForm({
        target: existing?.target ?? 'category',
        id: existing?.target_id ?? '',
        minimum_profit: start?.minimum_profit?.amount ?? '',
        minimum_profit_percent: start?.minimum_profit_percent ?? '',
        operational_cost: start?.operational_cost?.amount ?? '',
        coupons_allowed: start?.coupons_allowed ?? true,
    });
    const { data, setData, errors, processing } = form;
    const [chosen, setChosen] = useState<CouponChoice[]>([]);
    const kind = data.target === 'product' ? 'products' : 'categories';
    const placeholder = isGeneral
        ? t('billing.profit_rules.not_set_value')
        : t('billing.profit_rules.same_as_all');

    const submit = () => {
        const options = { preserveScroll: true, onSuccess: onClose };

        if (isGeneral) {
            form.put(WholesaleProfitRuleController.general.url(), options);
        } else {
            form.post(WholesaleProfitRuleController.store.url(), options);
        }
    };

    return (
        <CouponFormSidebar
            open={open}
            onClose={onClose}
            // Changing figures already there opens on the panel, nothing selected.
            editing={isGeneral ? general !== null : existing !== null}
            title={
                isGeneral
                    ? t('billing.profit_rules.general')
                    : existing
                      ? t('billing.profit_rules.edit_title', {
                            name: existing.label ?? '',
                        })
                      : t('billing.profit_rules.add')
            }
            submitLabel={t('billing.profit_rules.save')}
            description={t('billing.profit_rules.help')}
            dirty={form.isDirty}
            processing={processing}
            errors={errors}
            onSubmit={submit}
            data-test="profit-rule-drawer"
        >
            {!isGeneral && (
                <CouponFormSection
                    title={t('billing.profit_rules.section.covers')}
                >
                    {existing ? (
                        <div className="flex min-w-0 items-center gap-3 rounded-lg border px-3 py-2 @min-[30rem]:col-span-2">
                            {existing.target === 'product' ? (
                                <ProductThumb
                                    src={existing.image ?? null}
                                    label={existing.label ?? ''}
                                    className="size-9 rounded-lg"
                                />
                            ) : (
                                <span
                                    aria-hidden="true"
                                    className="bg-muted text-muted-foreground flex size-9 shrink-0 items-center justify-center rounded-lg border"
                                >
                                    <FolderTree className="size-4" />
                                </span>
                            )}
                            <span className="min-w-0 flex-1">
                                <span className="block truncate font-medium">
                                    {existing.label}
                                </span>
                                {existing.sku && (
                                    <span className="text-muted-foreground block truncate font-mono text-xs">
                                        {existing.sku}
                                    </span>
                                )}
                            </span>
                            <StatusPill
                                tone="neutral"
                                label={t(
                                    `billing.profit_rules.target.${existing.target}`,
                                )}
                            />
                        </div>
                    ) : (
                        <>
                            <ChoiceGroup
                                name="profit-target"
                                label={t('billing.profit_rules.kind')}
                                choices={(['category', 'product'] as const).map(
                                    (value) => ({
                                        value,
                                        label: t(
                                            `billing.profit_rules.target.${value}`,
                                        ),
                                        hint: t(
                                            `billing.profit_rules.target_hint.${value}`,
                                        ),
                                    }),
                                )}
                                value={data.target}
                                onChange={(value) => {
                                    setData((current) => ({
                                        ...current,
                                        target: value,
                                        id: '',
                                    }));
                                    setChosen([]);
                                }}
                                className="@min-[30rem]:col-span-2"
                            />
                            <WebsiteCouponPicker
                                // Each kind opens and searches on its own.
                                key={kind}
                                kind={kind}
                                single
                                picked={chosen}
                                onChange={(next) => {
                                    setChosen(next);
                                    setData('id', next[0]?.id ?? '');
                                }}
                                chooseLabel={t(
                                    `billing.profit_rules.choose.${data.target}`,
                                )}
                                description={t(
                                    `billing.profit_rules.choose_help.${data.target}`,
                                )}
                                {...(kind === 'products'
                                    ? {
                                          searchUrl:
                                              CouponController.products.url(),
                                      }
                                    : {
                                          options: categories.map((one) => ({
                                              id: one.value,
                                              name: one.label,
                                          })),
                                      })}
                            />
                            <InputError message={errors.id} />
                        </>
                    )}
                </CouponFormSection>
            )}

            {!isGeneral && (
                <CouponFormSection
                    title={t('billing.profit_rules.section.coupons')}
                >
                    <CouponSwitchRow
                        label={t('billing.profit_rules.coupons_allowed')}
                        checked={data.coupons_allowed}
                        onChange={(checked) =>
                            setData('coupons_allowed', checked)
                        }
                        className="@min-[30rem]:col-span-2"
                        data-test="profit-coupons-allowed"
                    />
                </CouponFormSection>
            )}

            {(isGeneral || data.coupons_allowed) && (
                <CouponFormSection
                    title={t('billing.profit_rules.section.figures')}
                >
                    <Notice
                        tone="info"
                        inset
                        className="@min-[30rem]:col-span-2"
                    >
                        {t(
                            `billing.profit_rules.figures_help.${isGeneral ? 'general' : 'override'}`,
                        )}
                    </Notice>
                    <CouponTextField
                        label={t('billing.profit_rules.minimum_profit')}
                        unit="৳"
                        inputMode="decimal"
                        value={data.minimum_profit}
                        error={errors.minimum_profit}
                        placeholder={placeholder}
                        onValue={(value) => setData('minimum_profit', value)}
                    />
                    <CouponTextField
                        label={t('billing.profit_rules.minimum_profit_percent')}
                        unit="%"
                        inputMode="decimal"
                        value={data.minimum_profit_percent}
                        error={errors.minimum_profit_percent}
                        placeholder={placeholder}
                        onValue={(value) =>
                            setData('minimum_profit_percent', value)
                        }
                    />
                    <CouponTextField
                        label={t('billing.profit_rules.operational_cost')}
                        unit="৳"
                        inputMode="decimal"
                        required={isGeneral}
                        value={data.operational_cost}
                        error={errors.operational_cost}
                        placeholder={placeholder}
                        onValue={(value) => setData('operational_cost', value)}
                    />
                </CouponFormSection>
            )}
        </CouponFormSidebar>
    );
}
