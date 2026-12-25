import { useForm } from '@inertiajs/react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import PartnerPicker, { type PartnerOption } from '@/components/partner-picker';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import CouponController from '@/actions/App/Http/Controllers/Admin/CouponController';
import type { Money } from '@/lib/money';

export type Option = { value: string; label: string };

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
    included_products: Option[];
    excluded_products: Option[];
    included_categories: Option[];
    excluded_categories: Option[];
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

/** A date with its time needs room to be read whole. */
const DATE_FIELD =
    '@max-[33rem]:sm:col-span-2 @min-[44rem]:@max-[51rem]:col-span-2';

/**
 * A coupon's form (D118, D124), laid out as a website coupon's is (owner,
 * 2026-12-21): the fields in cards (Discount, Who can use it, Budget, Limits)
 * and beside them a summary that says the coupon back as it is typed, with its
 * switch and its button. An empty limit says so in its own box.
 *
 * `copyOf` opens a new coupon with another's terms, its code left empty.
 */
export default function CouponForm({
    module,
    coupon,
    copyOf,
    choices,
    onDone,
}: {
    module: 'package' | 'wholesale';
    /** The coupon being changed; none makes a new one. */
    coupon: CouponRow | null;
    copyOf?: CouponRow | null;
    choices: CouponChoices;
    onDone: () => void;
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
    const label = (options: Option[], value: string) =>
        options.find((option) => option.value === value)?.label ?? '';
    const packageOptions = choices.packages.map((one) => ({
        value: one.value,
        label: one.label,
        note: null,
    }));
    const packageLabel =
        data.included_packages.length === 0
            ? t('billing.package_coupons.all_packages')
            : data.included_packages
                  .map((one) => label(choices.packages, one))
                  .join(', ');
    const togglePurchase = (value: string, on: boolean) =>
        setData(
            'purchases',
            on
                ? [...data.purchases, value]
                : data.purchases.filter((one) => one !== value),
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: onDone };

        if (coupon) {
            form.put(CouponController.update.url(coupon.id), options);
        } else {
            form.post(CouponController.store.url(), options);
        }
    };

    return (
        <form onSubmit={submit} className="@container">
            <div className="grid grid-cols-1 items-start gap-4 @min-[44rem]:grid-cols-[minmax(0,1fr)_16rem] @min-[50rem]:grid-cols-[minmax(0,1fr)_17rem] @min-[62rem]:grid-cols-[minmax(0,1fr)_21rem] @min-[62rem]:gap-6">
                <div className="min-w-0 space-y-4 @min-[62rem]:space-y-6">
                    <SectionCard
                        title={t('billing.package_coupons.section.discount')}
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <TextField
                            label={t('billing.package_coupons.field.code')}
                            error={errors.code}
                            required
                            value={data.code}
                            onValue={(value) =>
                                setData('code', value.toUpperCase())
                            }
                            placeholder="WELCOME20"
                            maxLength={40}
                            autoComplete="off"
                            className="font-mono uppercase"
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
                                            event.target.value as
                                                | 'percent'
                                                | 'fixed',
                                        )
                                    }
                                >
                                    <option value="percent">
                                        {t(
                                            'billing.package_coupons.type.percent',
                                        )}
                                    </option>
                                    <option value="fixed">
                                        {t(
                                            'billing.package_coupons.type.fixed',
                                        )}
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
                        />
                        {choices.scopes.length > 1 && (
                            <FormField
                                label={t(
                                    'billing.package_coupons.field.applies_to',
                                )}
                                error={errors.applies_to}
                            >
                                {(props) => (
                                    <NativeSelect
                                        {...props}
                                        value={data.applies_to}
                                        onChange={(event) =>
                                            setData(
                                                'applies_to',
                                                event.target.value,
                                            )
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
                        {!wholesale && (
                            <fieldset className="grid gap-2 sm:col-span-2">
                                <legend className="mb-1 text-sm font-medium">
                                    {t(
                                        'billing.package_coupons.field.purchases',
                                    )}
                                </legend>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {choices.purchases.map((option) => (
                                        <label
                                            key={option.value}
                                            className="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2 text-sm"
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
                        {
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
                        }
                        {
                            <FormField
                                label={t(
                                    'billing.package_coupons.field.excluded_packages',
                                )}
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
                        }
                        {wholesale &&
                            (
                                [
                                    [
                                        'included_products',
                                        'products',
                                        'products',
                                    ],
                                    ['excluded_products', 'products', 'none'],
                                    [
                                        'included_categories',
                                        'categories',
                                        'categories',
                                    ],
                                    [
                                        'excluded_categories',
                                        'categories',
                                        'none',
                                    ],
                                ] as const
                            ).map(([field, list, empty]) => (
                                <FormField
                                    key={field}
                                    label={t(
                                        `billing.package_coupons.field.${field}`,
                                    )}
                                    error={errors[field]}
                                    className="min-w-0"
                                >
                                    {(props) => (
                                        <PartnerPicker
                                            id={props.id}
                                            partners={choices[list]}
                                            value={data[field]}
                                            onChange={(value) =>
                                                setData(field, value)
                                            }
                                            placeholder={t(
                                                `billing.package_coupons.empty_limit.${empty}`,
                                            )}
                                        />
                                    )}
                                </FormField>
                            ))}
                        <FormField
                            label={t(
                                'billing.package_coupons.field.description',
                            )}
                            error={errors.description}
                            className="sm:col-span-2"
                        >
                            {(props) => (
                                <Textarea
                                    {...props}
                                    rows={2}
                                    maxLength={2000}
                                    value={data.description}
                                    placeholder={t(
                                        'billing.package_coupons.optional',
                                    )}
                                    onChange={(event) =>
                                        setData(
                                            'description',
                                            event.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>
                    </SectionCard>

                    <SectionCard
                        title={t('billing.package_coupons.section.partners')}
                        badge={
                            <StatusPill
                                tone="neutral"
                                label={t('billing.package_coupons.optional')}
                            />
                        }
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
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
                        <SwitchRow
                            label={t(
                                'billing.package_coupons.field.assigned_only',
                            )}
                            checked={data.assigned_only}
                            onChange={(checked) =>
                                setData('assigned_only', checked)
                            }
                        />
                        <SwitchRow
                            label={t('billing.package_coupons.field.automatic')}
                            checked={data.automatic}
                            onChange={(checked) =>
                                setData('automatic', checked)
                            }
                        />
                        {data.automatic && (
                            <TextField
                                label={t(
                                    'billing.package_coupons.field.priority',
                                )}
                                error={errors.priority}
                                type="number"
                                min={0}
                                max={1000}
                                value={data.priority}
                                onValue={(value) => setData('priority', value)}
                            />
                        )}
                        <FormField
                            label={t(
                                'billing.package_coupons.field.included_partners',
                            )}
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
                            label={t(
                                'billing.package_coupons.field.excluded_partners',
                            )}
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
                    </SectionCard>

                    <SectionCard
                        title={t('billing.package_coupons.section.budget')}
                        badge={
                            <StatusPill
                                tone="neutral"
                                label={t('billing.package_coupons.optional')}
                            />
                        }
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <TextField
                            label={t(
                                'billing.package_coupons.field.budget_total',
                            )}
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
                            label={t(
                                'billing.package_coupons.field.budget_daily',
                            )}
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
                            onValue={(value) =>
                                setData('budget_per_partner', value)
                            }
                            inputMode="decimal"
                            placeholder={t(
                                'billing.package_coupons.empty_limit.budget',
                            )}
                        />
                        <FormField
                            label={t(
                                'billing.package_coupons.field.over_limit',
                            )}
                            error={errors.over_limit}
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    value={data.over_limit}
                                    onChange={(event) =>
                                        setData(
                                            'over_limit',
                                            event.target.value,
                                        )
                                    }
                                >
                                    {choices.over_limits.map((option) => (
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
                        <SwitchRow
                            label={t('billing.package_coupons.field.give_back')}
                            checked={data.give_back_on_refund}
                            onChange={(checked) =>
                                setData('give_back_on_refund', checked)
                            }
                            className="sm:col-span-2"
                        />
                    </SectionCard>

                    <SectionCard
                        title={t('billing.package_coupons.section.limits')}
                        badge={
                            <StatusPill
                                tone="neutral"
                                label={t('billing.package_coupons.optional')}
                            />
                        }
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <FormField
                            label={t('billing.package_coupons.field.starts_at')}
                            error={errors.starts_at}
                            className={cn('min-w-0', DATE_FIELD)}
                        >
                            {(props) => (
                                <DateField
                                    {...props}
                                    time
                                    defaultTime="00:00"
                                    value={data.starts_at}
                                    onChange={(value) =>
                                        setData('starts_at', value)
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t(
                                'billing.package_coupons.field.expires_at',
                            )}
                            error={errors.expires_at}
                            className={cn('min-w-0', DATE_FIELD)}
                        >
                            {(props) => (
                                <DateField
                                    {...props}
                                    time
                                    end
                                    value={data.expires_at}
                                    onChange={(value) =>
                                        setData('expires_at', value)
                                    }
                                />
                            )}
                        </FormField>
                        <TextField
                            label={t(
                                'billing.package_coupons.field.usage_limit',
                            )}
                            error={errors.usage_limit}
                            type="number"
                            min={1}
                            value={data.usage_limit}
                            onValue={(value) => setData('usage_limit', value)}
                            placeholder={t(
                                'billing.package_coupons.empty_limit.uses',
                            )}
                        />
                        <TextField
                            label={t(
                                'billing.package_coupons.field.per_partner',
                            )}
                            error={errors.per_partner}
                            type="number"
                            min={1}
                            value={data.per_partner}
                            onValue={(value) => setData('per_partner', value)}
                            placeholder={t(
                                'billing.package_coupons.empty_limit.uses',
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
                                onValue={(value) =>
                                    setData('minimum_quantity', value)
                                }
                                placeholder={t(
                                    'billing.package_coupons.empty_limit.pieces',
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
                        {percent && (
                            <TextField
                                label={t(
                                    'billing.package_coupons.field.max_discount',
                                )}
                                error={errors.max_discount}
                                unit="৳"
                                value={data.max_discount}
                                onValue={(value) =>
                                    setData('max_discount', value)
                                }
                                inputMode="decimal"
                                placeholder={t(
                                    'billing.package_coupons.empty_limit.maximum',
                                )}
                            />
                        )}
                    </SectionCard>
                </div>

                <aside className="min-w-0 @min-[44rem]:sticky @min-[44rem]:top-20">
                    <SectionCard
                        title={t('billing.package_coupons.section.summary')}
                        contentClassName="space-y-4"
                    >
                        <div
                            className="border-brand/40 bg-brand-subtle rounded-lg border border-dashed px-4 py-4 text-center"
                            data-test="coupon-ticket"
                        >
                            <p
                                className={cn(
                                    'truncate text-lg',
                                    data.code === ''
                                        ? 'text-muted-foreground'
                                        : 'font-mono font-semibold tracking-wide',
                                )}
                            >
                                {data.code ||
                                    t('billing.package_coupons.your_code')}
                            </p>
                            {data.value !== '' && (
                                <p className="text-brand mt-0.5 text-sm font-medium">
                                    {t(
                                        percent
                                            ? 'billing.package_coupons.off_percent'
                                            : 'billing.package_coupons.off_amount',
                                        { value: data.value },
                                    )}
                                </p>
                            )}
                        </div>

                        <dl className="space-y-2.5 text-sm">
                            <SummaryRow
                                label={t(
                                    'billing.package_coupons.field.applies_to',
                                )}
                            >
                                {label(choices.scopes, data.applies_to)}
                            </SummaryRow>
                            {!wholesale && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.package',
                                    )}
                                >
                                    {packageLabel}
                                </SummaryRow>
                            )}
                            <SummaryRow
                                label={t(
                                    'billing.package_coupons.field.audience',
                                )}
                            >
                                {label(choices.audiences, data.audience)}
                            </SummaryRow>
                            {data.budget_total !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.budget_total',
                                    )}
                                >
                                    ৳{data.budget_total}
                                </SummaryRow>
                            )}
                            {data.min_spend !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.min_spend',
                                    )}
                                >
                                    ৳{data.min_spend}
                                </SummaryRow>
                            )}
                            {percent && data.max_discount !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.max_discount',
                                    )}
                                >
                                    ৳{data.max_discount}
                                </SummaryRow>
                            )}
                            {data.usage_limit !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.usage_limit',
                                    )}
                                >
                                    {data.usage_limit}
                                </SummaryRow>
                            )}
                            {data.starts_at !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.starts_at',
                                    )}
                                >
                                    {moment(data.starts_at)}
                                </SummaryRow>
                            )}
                            <SummaryRow
                                label={t(
                                    'billing.package_coupons.field.expires_at',
                                )}
                            >
                                {data.expires_at === ''
                                    ? t(
                                          'billing.package_coupons.empty_limit.end',
                                      )
                                    : moment(data.expires_at)}
                            </SummaryRow>
                        </dl>

                        <div className="flex items-center justify-between gap-3 border-t pt-4 text-sm font-medium">
                            {t('billing.package_coupons.field.active')}
                            <ToggleSwitch
                                checked={data.is_active}
                                label={t(
                                    'billing.package_coupons.field.active',
                                )}
                                onCheckedChange={(checked) =>
                                    setData('is_active', checked)
                                }
                            />
                        </div>

                        <div className="grid gap-2">
                            <Button
                                type="submit"
                                disabled={processing}
                                data-test="coupon-submit"
                            >
                                {processing && <Spinner />}
                                {t(
                                    coupon
                                        ? 'billing.package_coupons.save'
                                        : 'billing.package_coupons.create',
                                )}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={onDone}
                            >
                                {t('billing.package_coupons.cancel')}
                            </Button>
                        </div>
                    </SectionCard>
                </aside>
            </div>
        </form>
    );
}

/** A labelled box to type in, with the unit it is in shown inside it. */
function TextField({
    label,
    error,
    required,
    unit,
    onValue,
    className,
    ...input
}: Omit<ComponentProps<typeof Input>, 'onChange'> & {
    label: string;
    error?: string;
    unit?: '%' | '৳';
    onValue: (value: string) => void;
}) {
    return (
        <FormField
            label={label}
            error={error}
            required={required}
            className="min-w-0"
        >
            {(props) => (
                <div className="relative min-w-0">
                    {unit && (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'text-muted-foreground pointer-events-none absolute inset-y-0 flex items-center text-sm',
                                unit === '%' ? 'right-3' : 'left-3',
                            )}
                        >
                            {unit}
                        </span>
                    )}
                    <Input
                        {...props}
                        {...input}
                        className={cn(
                            unit === '%' && 'pr-8',
                            unit === '৳' && 'pl-7',
                            className,
                        )}
                        onChange={(event) => onValue(event.target.value)}
                    />
                </div>
            )}
        </FormField>
    );
}

/** A yes-or-no setting, laid out as tall as a field beside it. */
function SwitchRow({
    label,
    checked,
    onChange,
    className,
}: {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'flex min-h-9 items-center justify-between gap-3 self-end rounded-lg border px-3 py-2 text-sm',
                className,
            )}
        >
            <span>{label}</span>
            <ToggleSwitch
                checked={checked}
                label={label}
                onCheckedChange={onChange}
            />
        </div>
    );
}

function SummaryRow({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="min-w-0 text-right font-medium">{children}</dd>
        </div>
    );
}

/** The day and time typed, as the rest of the page writes dates. */
function moment(value: string): string {
    return new Date(value).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}
