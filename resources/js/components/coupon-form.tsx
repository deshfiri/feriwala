import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import CouponFormSidebar, {
    CouponFormSection,
    CouponSwitchRow,
    CouponTextField as TextField,
} from '@/components/coupons/coupon-form-sidebar';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import PartnerPicker, { type PartnerOption } from '@/components/partner-picker';
import StatusPill from '@/components/status-pill';
import { Checkbox } from '@/components/ui/checkbox';
import WebsiteCouponPicker from '@/components/website-coupon-picker';
import { useTranslation } from '@/hooks/use-translation';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import type { Money } from '@/lib/money';
import type { CouponChoice } from '@/types/website';

export type Option = { value: string; label: string };

/** A product or category a coupon holds; a product with its BPC and photo. */
export type CatalogueOption = Option & {
    sku?: string | null;
    image?: string | null;
};

type CatalogueField =
    | 'included_products'
    | 'excluded_products'
    | 'included_categories'
    | 'excluded_categories';

type CatalogueLimit = 'all' | 'categories' | 'products';

const LIMITS: CatalogueLimit[] = ['all', 'categories', 'products'];

/** A product or category is never both only and never counted. */
const opposite: Record<CatalogueField, CatalogueField> = {
    included_products: 'excluded_products',
    excluded_products: 'included_products',
    included_categories: 'excluded_categories',
    excluded_categories: 'included_categories',
};

export type CouponState =
    | 'on'
    | 'scheduled'
    | 'expired'
    | 'used_up'
    | 'off'
    | 'archived';

export type CouponRow = {
    id: string;
    module: 'package' | 'wholesale';
    code: string;
    name: string;
    description: string | null;
    type: 'percent' | 'fixed';
    percent_off: string | null;
    amount_off: Money | null;
    applies_to: string;
    included_packages: Option[];
    excluded_packages: Option[];
    purchases: string[];
    automatic: boolean;
    priority: number;
    minimum_quantity: number | null;
    included_products: CatalogueOption[];
    excluded_products: CatalogueOption[];
    included_categories: CatalogueOption[];
    excluded_categories: CatalogueOption[];
    min_spend: Money | null;
    max_discount: Money | null;
    usage_limit: number | null;
    per_partner: number | null;
    audience: string;
    assigned_only: boolean;
    included_partners: PartnerOption[];
    excluded_partners: PartnerOption[];
    budget_total: Money | null;
    budget_daily: Money | null;
    budget_per_partner: Money | null;
    budget_used: Money;
    budget_left: Money | null;
    over_limit: string;
    give_back_on_refund: boolean;
    uses: number;
    discount_given: Money;
    version: number;
    starts_at: string;
    expires_at: string | null;
    is_active: boolean;
    archived: boolean;
    state: CouponState;
    url: string;
};

export type CouponChoices = {
    scopes: Option[];
    packages: Option[];
    partners: PartnerOption[];
    audiences: Option[];
    over_limits: Option[];
    purchases: Option[];
    products: PartnerOption[];
    categories: PartnerOption[];
};

/**
 * A coupon's form (D118, D124) in the side panel every coupon shares (owner,
 * 2026-12-25): its details, the discount, where it works, who can use it, its
 * budget, then its dates and limits. What a field needs is shown only when it
 * matters (the most off only for a share, the priority only for a coupon that
 * applies itself, products and categories only on a wholesale one).
 *
 * `copyOf` opens a new coupon with another's terms, its code left empty.
 */
export default function CouponForm({
    module,
    coupon,
    copyOf,
    choices,
    open,
    onClose,
}: {
    module: 'package' | 'wholesale';
    /** The coupon being changed; none makes a new one. */
    coupon: CouponRow | null;
    copyOf?: CouponRow | null;
    choices: CouponChoices;
    open: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const from = coupon ?? copyOf ?? null;

    const form = useForm({
        module,
        code: coupon?.code ?? '',
        name: from && from.name !== from.code ? from.name : '',
        description: from?.description ?? '',
        type: from?.type ?? 'percent',
        value: from?.percent_off ?? from?.amount_off?.amount ?? '',
        applies_to: from?.applies_to ?? choices.scopes[0]?.value ?? '',
        included_packages:
            from?.included_packages.map((one) => one.value) ?? [],
        excluded_packages:
            from?.excluded_packages.map((one) => one.value) ?? [],
        purchases: from?.purchases ?? ['activation'],
        automatic: from?.automatic ?? false,
        priority: from?.priority?.toString() ?? '0',
        minimum_quantity: from?.minimum_quantity?.toString() ?? '',
        included_products:
            from?.included_products.map((one) => one.value) ?? [],
        excluded_products:
            from?.excluded_products.map((one) => one.value) ?? [],
        included_categories:
            from?.included_categories.map((one) => one.value) ?? [],
        excluded_categories:
            from?.excluded_categories.map((one) => one.value) ?? [],
        starts_at: coupon?.starts_at ?? '',
        expires_at: from?.expires_at ?? '',
        usage_limit: from?.usage_limit?.toString() ?? '',
        per_partner: from?.per_partner?.toString() ?? '',
        min_spend: from?.min_spend?.amount ?? '',
        max_discount: from?.max_discount?.amount ?? '',
        audience: from?.audience ?? 'anyone',
        assigned_only: from?.assigned_only ?? false,
        included_partners:
            from?.included_partners.map((partner) => partner.value) ?? [],
        excluded_partners:
            from?.excluded_partners.map((partner) => partner.value) ?? [],
        budget_total: from?.budget_total?.amount ?? '',
        budget_daily: from?.budget_daily?.amount ?? '',
        budget_per_partner: from?.budget_per_partner?.amount ?? '',
        over_limit: from?.over_limit ?? 'reduce',
        give_back_on_refund: from?.give_back_on_refund ?? true,
        is_active: coupon?.is_active ?? true,
    });
    const { data, setData, errors, processing } = form;
    const percent = data.type === 'percent';
    const wholesale = module === 'wholesale';
    const packageOptions = choices.packages.map((one) => ({
        value: one.value,
        label: one.label,
        note: null,
    }));
    // What the product and category pickers show, beside the ids the form sends.
    const [catalogue, setCatalogue] = useState<
        Record<CatalogueField, CouponChoice[]>
    >(() => ({
        included_products: (from?.included_products ?? []).map(toChoice),
        excluded_products: (from?.excluded_products ?? []).map(toChoice),
        included_categories: (from?.included_categories ?? []).map(toChoice),
        excluded_categories: (from?.excluded_categories ?? []).map(toChoice),
    }));
    // "Applies to", as a website coupon has it (owner, 2026-12-26): the whole
    // cart, or only the products or categories chosen beside it.
    const [limit, setLimit] = useState<CatalogueLimit>(() =>
        (from?.included_products.length ?? 0) > 0
            ? 'products'
            : (from?.included_categories.length ?? 0) > 0
              ? 'categories'
              : 'all',
    );
    const changeLimit = (next: CatalogueLimit) => {
        setLimit(next);

        // Only the list "Applies to" names is kept, so no rule hides behind it.
        if (next !== 'products') {
            pickCatalogue('included_products', []);
        }

        if (next !== 'categories') {
            pickCatalogue('included_categories', []);
        }
    };
    const pickCatalogue = (field: CatalogueField, next: CouponChoice[]) => {
        setCatalogue((current) => ({ ...current, [field]: next }));
        setData(
            field,
            next.map((one) => one.id),
        );
    };
    const categoryChoices = choices.categories.map((one) => ({
        id: one.value,
        name: one.label,
    }));
    const togglePurchase = (value: string, on: boolean) =>
        setData(
            'purchases',
            on
                ? [...data.purchases, value]
                : data.purchases.filter((one) => one !== value),
        );

    const submit = () => {
        // The list behind keeps its search, filters and page, and its rows
        // and figures come back fresh; the panel closes once it is saved.
        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        };

        if (coupon) {
            form.put(CouponController.update.url(coupon.id), options);
        } else {
            form.post(CouponController.store.url(), options);
        }
    };

    return (
        <CouponFormSidebar
            open={open}
            onClose={onClose}
            editing={coupon !== null}
            description={
                coupon?.code ??
                t(
                    wholesale
                        ? 'billing.package_coupons.drawer.wholesale'
                        : 'billing.package_coupons.drawer.package',
                )
            }
            dirty={form.isDirty}
            processing={processing}
            errors={errors}
            onSubmit={submit}
        >
            <CouponFormSection
                title={t('billing.package_coupons.section.details')}
            >
                <TextField
                    label={t('billing.package_coupons.field.code')}
                    error={errors.code}
                    required
                    value={data.code}
                    onValue={(value) => setData('code', value.toUpperCase())}
                    placeholder="WELCOME20"
                    maxLength={40}
                    autoComplete="off"
                    className="font-mono uppercase"
                    autoFocus={coupon === null}
                />
                <TextField
                    label={t('billing.package_coupons.field.name')}
                    error={errors.name}
                    value={data.name}
                    onValue={(value) => setData('name', value)}
                    placeholder={t('billing.package_coupons.optional')}
                    maxLength={191}
                />
                <FormField
                    label={t('billing.package_coupons.field.description')}
                    error={errors.description}
                    className="@min-[30rem]:col-span-2"
                >
                    {(props) => (
                        <Textarea
                            {...props}
                            rows={2}
                            maxLength={2000}
                            value={data.description}
                            placeholder={t('billing.package_coupons.optional')}
                            onChange={(event) =>
                                setData('description', event.target.value)
                            }
                        />
                    )}
                </FormField>
                <CouponSwitchRow
                    label={t('billing.package_coupons.field.active')}
                    checked={data.is_active}
                    onChange={(checked) => setData('is_active', checked)}
                    className="@min-[30rem]:col-span-2"
                    data-test="coupon-active"
                />
            </CouponFormSection>

            <CouponFormSection
                title={t('billing.package_coupons.section.discount')}
            >
                <FormField
                    label={t('billing.package_coupons.field.type')}
                    error={errors.type}
                >
                    {(props) => (
                        <NativeSelect
                            {...props}
                            value={data.type}
                            onChange={(event) =>
                                setData(
                                    'type',
                                    event.target.value as 'percent' | 'fixed',
                                )
                            }
                        >
                            <option value="percent">
                                {t('billing.package_coupons.type.percent')}
                            </option>
                            <option value="fixed">
                                {t('billing.package_coupons.type.fixed')}
                            </option>
                        </NativeSelect>
                    )}
                </FormField>
                <TextField
                    label={t(
                        percent
                            ? 'billing.package_coupons.field.value_percent'
                            : 'billing.package_coupons.field.value_fixed',
                    )}
                    error={errors.value}
                    required
                    unit={percent ? '%' : '৳'}
                    value={data.value}
                    onValue={(value) => setData('value', value)}
                    inputMode="decimal"
                    placeholder={percent ? '10' : '0.00'}
                />
                {choices.scopes.length > 1 && (
                    <FormField
                        label={t('billing.package_coupons.field.applies_to')}
                        error={errors.applies_to}
                    >
                        {(props) => (
                            <NativeSelect
                                {...props}
                                value={data.applies_to}
                                onChange={(event) =>
                                    setData('applies_to', event.target.value)
                                }
                            >
                                {choices.scopes.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        )}
                    </FormField>
                )}
                {percent && (
                    <TextField
                        label={t('billing.package_coupons.field.max_discount')}
                        error={errors.max_discount}
                        unit="৳"
                        value={data.max_discount}
                        onValue={(value) => setData('max_discount', value)}
                        inputMode="decimal"
                        placeholder={t(
                            'billing.package_coupons.empty_limit.maximum',
                        )}
                    />
                )}
                <TextField
                    label={t('billing.package_coupons.field.min_spend')}
                    error={errors.min_spend}
                    unit="৳"
                    value={data.min_spend}
                    onValue={(value) => setData('min_spend', value)}
                    inputMode="decimal"
                    placeholder={t(
                        'billing.package_coupons.empty_limit.minimum',
                    )}
                />
                {wholesale && (
                    <TextField
                        label={t(
                            'billing.package_coupons.field.minimum_quantity',
                        )}
                        error={errors.minimum_quantity}
                        type="number"
                        min={1}
                        value={data.minimum_quantity}
                        onValue={(value) => setData('minimum_quantity', value)}
                        placeholder={t(
                            'billing.package_coupons.empty_limit.pieces',
                        )}
                    />
                )}
            </CouponFormSection>

            <CouponFormSection
                title={t('billing.package_coupons.section.where')}
            >
                {!wholesale && (
                    <fieldset className="grid gap-2 @min-[30rem]:col-span-2">
                        <legend className="mb-2 text-sm font-medium">
                            {t('billing.package_coupons.field.purchases')}
                        </legend>
                        <div className="grid gap-2 @min-[30rem]:grid-cols-2">
                            {choices.purchases.map((option) => (
                                <label
                                    key={option.value}
                                    className="flex min-h-9 cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2 text-sm"
                                >
                                    <Checkbox
                                        checked={data.purchases.includes(
                                            option.value,
                                        )}
                                        onCheckedChange={(checked) =>
                                            togglePurchase(
                                                option.value,
                                                checked === true,
                                            )
                                        }
                                    />
                                    {option.label}
                                </label>
                            ))}
                        </div>
                        {errors.purchases && (
                            <p className="text-danger text-sm font-medium">
                                {errors.purchases}
                            </p>
                        )}
                    </fieldset>
                )}
                <FormField
                    label={t(
                        wholesale
                            ? 'billing.package_coupons.field.partner_packages'
                            : 'billing.package_coupons.field.included_packages',
                    )}
                    error={errors.included_packages}
                    className="min-w-0"
                >
                    {(props) => (
                        <PartnerPicker
                            id={props.id}
                            partners={packageOptions}
                            value={data.included_packages}
                            onChange={(value) =>
                                setData('included_packages', value)
                            }
                            placeholder={t(
                                'billing.package_coupons.empty_limit.packages',
                            )}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('billing.package_coupons.field.excluded_packages')}
                    error={errors.excluded_packages}
                    className="min-w-0"
                >
                    {(props) => (
                        <PartnerPicker
                            id={props.id}
                            partners={packageOptions}
                            value={data.excluded_packages}
                            onChange={(value) =>
                                setData('excluded_packages', value)
                            }
                            placeholder={t(
                                'billing.package_coupons.empty_limit.excluded_packages',
                            )}
                        />
                    )}
                </FormField>
                {wholesale && (
                    <>
                        <FormField
                            label={t('billing.package_coupons.field.limit')}
                            error={
                                errors.included_products ??
                                errors.included_categories
                            }
                            className="min-w-0"
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    value={limit}
                                    data-test="coupon-limit"
                                    onChange={(event) =>
                                        changeLimit(
                                            event.target
                                                .value as CatalogueLimit,
                                        )
                                    }
                                >
                                    {LIMITS.map((option) => (
                                        <option key={option} value={option}>
                                            {t(
                                                `billing.package_coupons.limit.${option}`,
                                            )}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                        {limit !== 'all' && (
                            <WebsiteCouponPicker
                                // Each list opens and searches on its own.
                                key={limit}
                                kind={limit}
                                picked={catalogue[`included_${limit}`]}
                                unavailable={catalogue[`excluded_${limit}`].map(
                                    (one) => one.id,
                                )}
                                onChange={(next) =>
                                    pickCatalogue(`included_${limit}`, next)
                                }
                                description={t(
                                    `billing.package_coupons.picker.only.${limit}`,
                                )}
                                {...(limit === 'products'
                                    ? {
                                          searchUrl:
                                              CouponController.products.url(),
                                      }
                                    : { options: categoryChoices })}
                            />
                        )}
                        {(
                            [
                                ['excluded_products', 'products'],
                                ['excluded_categories', 'categories'],
                            ] as const
                        ).map(([field, kind]) => (
                            <CatalogueGroup
                                key={field}
                                field={field}
                                kind={kind}
                                empty={t(
                                    'billing.package_coupons.empty_limit.none',
                                )}
                                description={t(
                                    `billing.package_coupons.picker.never.${kind}`,
                                )}
                                picked={catalogue[field]}
                                unavailable={catalogue[opposite[field]].map(
                                    (one) => one.id,
                                )}
                                onChange={(next) => pickCatalogue(field, next)}
                                error={errors[field]}
                                {...(kind === 'products'
                                    ? {
                                          searchUrl:
                                              CouponController.products.url(),
                                      }
                                    : { options: categoryChoices })}
                            />
                        ))}
                    </>
                )}
            </CouponFormSection>

            <CouponFormSection
                title={t('billing.package_coupons.section.partners')}
                optional
            >
                <FormField
                    label={t('billing.package_coupons.field.audience')}
                    error={errors.audience}
                >
                    {(props) => (
                        <NativeSelect
                            {...props}
                            value={data.audience}
                            onChange={(event) =>
                                setData('audience', event.target.value)
                            }
                        >
                            {choices.audiences.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </FormField>
                <CouponSwitchRow
                    label={t('billing.package_coupons.field.assigned_only')}
                    checked={data.assigned_only}
                    onChange={(checked) => setData('assigned_only', checked)}
                />
                <FormField
                    label={t('billing.package_coupons.field.included_partners')}
                    error={errors.included_partners}
                    className="min-w-0"
                >
                    {(props) => (
                        <PartnerPicker
                            id={props.id}
                            invalid={Boolean(errors.included_partners)}
                            partners={choices.partners}
                            value={data.included_partners}
                            onChange={(value) =>
                                setData('included_partners', value)
                            }
                            placeholder={t(
                                'billing.package_coupons.empty_limit.partners',
                            )}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('billing.package_coupons.field.excluded_partners')}
                    error={errors.excluded_partners}
                    className="min-w-0"
                >
                    {(props) => (
                        <PartnerPicker
                            id={props.id}
                            invalid={Boolean(errors.excluded_partners)}
                            partners={choices.partners}
                            value={data.excluded_partners}
                            onChange={(value) =>
                                setData('excluded_partners', value)
                            }
                            placeholder={t(
                                'billing.package_coupons.empty_limit.excluded',
                            )}
                        />
                    )}
                </FormField>
                <CouponSwitchRow
                    label={t('billing.package_coupons.field.automatic')}
                    checked={data.automatic}
                    onChange={(checked) => setData('automatic', checked)}
                />
                {data.automatic && (
                    <TextField
                        label={t('billing.package_coupons.field.priority')}
                        error={errors.priority}
                        type="number"
                        min={0}
                        max={1000}
                        value={data.priority}
                        onValue={(value) => setData('priority', value)}
                        placeholder="0"
                    />
                )}
            </CouponFormSection>

            <CouponFormSection
                title={t('billing.package_coupons.section.budget')}
                optional
            >
                <TextField
                    label={t('billing.package_coupons.field.budget_total')}
                    error={errors.budget_total}
                    unit="৳"
                    value={data.budget_total}
                    onValue={(value) => setData('budget_total', value)}
                    inputMode="decimal"
                    placeholder={t(
                        'billing.package_coupons.empty_limit.budget',
                    )}
                />
                <TextField
                    label={t('billing.package_coupons.field.budget_daily')}
                    error={errors.budget_daily}
                    unit="৳"
                    value={data.budget_daily}
                    onValue={(value) => setData('budget_daily', value)}
                    inputMode="decimal"
                    placeholder={t(
                        'billing.package_coupons.empty_limit.budget',
                    )}
                />
                <TextField
                    label={t(
                        'billing.package_coupons.field.budget_per_partner',
                    )}
                    error={errors.budget_per_partner}
                    unit="৳"
                    value={data.budget_per_partner}
                    onValue={(value) => setData('budget_per_partner', value)}
                    inputMode="decimal"
                    placeholder={t(
                        'billing.package_coupons.empty_limit.budget',
                    )}
                />
                <FormField
                    label={t('billing.package_coupons.field.over_limit')}
                    error={errors.over_limit}
                >
                    {(props) => (
                        <NativeSelect
                            {...props}
                            value={data.over_limit}
                            onChange={(event) =>
                                setData('over_limit', event.target.value)
                            }
                        >
                            {choices.over_limits.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </FormField>
                <CouponSwitchRow
                    label={t('billing.package_coupons.field.give_back')}
                    checked={data.give_back_on_refund}
                    onChange={(checked) =>
                        setData('give_back_on_refund', checked)
                    }
                    className="@min-[30rem]:col-span-2"
                />
            </CouponFormSection>

            <CouponFormSection
                title={t('billing.package_coupons.section.schedule')}
                optional
            >
                <FormField
                    label={t('billing.package_coupons.field.starts_at')}
                    error={errors.starts_at}
                    className="min-w-0"
                >
                    {(props) => (
                        <DateField
                            {...props}
                            time
                            defaultTime="00:00"
                            value={data.starts_at}
                            onChange={(value) => setData('starts_at', value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('billing.package_coupons.field.expires_at')}
                    error={errors.expires_at}
                    className="min-w-0"
                >
                    {(props) => (
                        <DateField
                            {...props}
                            time
                            end
                            value={data.expires_at}
                            onChange={(value) => setData('expires_at', value)}
                        />
                    )}
                </FormField>
                <TextField
                    label={t('billing.package_coupons.field.usage_limit')}
                    error={errors.usage_limit}
                    type="number"
                    min={1}
                    value={data.usage_limit}
                    onValue={(value) => setData('usage_limit', value)}
                    placeholder={t('billing.package_coupons.empty_limit.uses')}
                />
                <TextField
                    label={t('billing.package_coupons.field.per_partner')}
                    error={errors.per_partner}
                    type="number"
                    min={1}
                    value={data.per_partner}
                    onValue={(value) => setData('per_partner', value)}
                    placeholder={t('billing.package_coupons.empty_limit.uses')}
                />
            </CouponFormSection>
        </CouponFormSidebar>
    );
}

function toChoice(one: CatalogueOption): CouponChoice {
    return {
        id: one.value,
        name: one.label,
        sku: one.sku ?? undefined,
        image: one.image ?? null,
    };
}

/**
 * A wholesale coupon's products or categories, chosen the way a website
 * coupon's are (owner, 2026-12-21 and 2026-12-26): the field's name and how
 * many it holds, a button that opens Banij's right-hand panel to choose them,
 * and the chosen ones in rows beneath, the whole width of the form.
 */
function CatalogueGroup({
    field,
    kind,
    empty,
    description,
    picked,
    unavailable,
    onChange,
    error,
    searchUrl,
    options,
}: {
    field: CatalogueField;
    kind: 'products' | 'categories';
    /** What it means while nothing is chosen. */
    empty: string;
    description: string;
    picked: CouponChoice[];
    /** Chosen in the opposite list, so not offered here. */
    unavailable: string[];
    onChange: (next: CouponChoice[]) => void;
    error?: string;
    searchUrl?: string;
    options?: CouponChoice[];
}) {
    const { t } = useTranslation();
    const labelId = `coupon-${field}`;

    return (
        <div
            role="group"
            aria-labelledby={labelId}
            aria-invalid={error ? true : undefined}
            data-test={`coupon-${field}`}
            className="grid min-w-0 grid-cols-1 items-center gap-x-3 gap-y-2 sm:grid-cols-[minmax(0,1fr)_auto] @min-[30rem]:col-span-2"
        >
            <div className="flex min-w-0 flex-wrap items-center gap-2">
                <span id={labelId} className="text-sm font-medium">
                    {t(`billing.package_coupons.field.${field}`)}
                </span>
                <StatusPill
                    tone={picked.length > 0 ? 'info' : 'neutral'}
                    label={
                        picked.length > 0
                            ? t('billing.package_coupons.picker.chosen', {
                                  count: picked.length,
                              })
                            : empty
                    }
                />
            </div>
            <WebsiteCouponPicker
                kind={kind}
                picked={picked}
                onChange={onChange}
                description={description}
                unavailable={unavailable}
                {...(searchUrl ? { searchUrl } : { options })}
            />
            <InputError message={error} />
        </div>
    );
}
