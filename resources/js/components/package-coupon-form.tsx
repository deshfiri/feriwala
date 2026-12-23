import { useForm } from '@inertiajs/react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import PackageCouponController from '@/actions/App/Http/Controllers/Admin/PackageCouponController';
import type { Money } from '@/lib/money';

export type Option = { value: string; label: string };

export type PackageCouponRow = {
    id: string;
    code: string;
    name: string;
    type: 'percent' | 'fixed';
    percent_off: string | null;
    amount_off: Money | null;
    applies_to: string;
    package: Option | null;
    min_spend: Money | null;
    max_discount: Money | null;
    usage_limit: number | null;
    per_partner: number | null;
    uses: number;
    discount_given: Money;
    starts_at: string;
    expires_at: string | null;
    is_active: boolean;
    state: 'on' | 'scheduled' | 'expired' | 'used_up' | 'off';
};

export type PackageCouponChoices = {
    scopes: Option[];
    packages: Option[];
};

/** A date with its time needs room to be read whole. */
const DATE_FIELD =
    '@max-[33rem]:sm:col-span-2 @min-[44rem]:@max-[51rem]:col-span-2';

/**
 * A package coupon's form (D118), laid out exactly as a website coupon's is
 * (owner, 2026-12-21): the fields in two cards, Discount and Limits, and
 * beside them a summary that says the coupon back as it is typed, with its
 * switch and its button. An empty limit says so in its own box.
 */
export default function PackageCouponForm({
    coupon,
    choices,
    onDone,
}: {
    /** The coupon being changed; none makes a new one. */
    coupon: PackageCouponRow | null;
    choices: PackageCouponChoices;
    onDone: () => void;
}) {
    const { t } = useTranslation();

    const form = useForm({
        code: coupon?.code ?? '',
        name: coupon && coupon.name !== coupon.code ? coupon.name : '',
        type: coupon?.type ?? 'percent',
        value: coupon?.percent_off ?? coupon?.amount_off?.amount ?? '',
        applies_to: coupon?.applies_to ?? choices.scopes[0]?.value ?? '',
        package: coupon?.package?.value ?? '',
        starts_at: coupon?.starts_at ?? '',
        expires_at: coupon?.expires_at ?? '',
        usage_limit: coupon?.usage_limit?.toString() ?? '',
        per_partner: coupon?.per_partner?.toString() ?? '',
        min_spend: coupon?.min_spend?.amount ?? '',
        max_discount: coupon?.max_discount?.amount ?? '',
        is_active: coupon?.is_active ?? true,
    });
    const { data, setData, errors, processing } = form;
    const percent = data.type === 'percent';
    const scopeLabel =
        choices.scopes.find((scope) => scope.value === data.applies_to)
            ?.label ?? '';
    const packageLabel =
        choices.packages.find((option) => option.value === data.package)
            ?.label ?? t('billing.package_coupons.all_packages');

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: onDone };

        if (coupon) {
            form.put(PackageCouponController.update.url(coupon.id), options);
        } else {
            form.post(PackageCouponController.store.url(), options);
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
                        <FormField
                            label={t('billing.package_coupons.field.package')}
                            error={errors.package}
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    value={data.package}
                                    onChange={(event) =>
                                        setData('package', event.target.value)
                                    }
                                >
                                    <option value="">
                                        {t(
                                            'billing.package_coupons.all_packages',
                                        )}
                                    </option>
                                    {choices.packages.map((option) => (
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
                            data-test="package-coupon-ticket"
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
                                {scopeLabel}
                            </SummaryRow>
                            <SummaryRow
                                label={t(
                                    'billing.package_coupons.field.package',
                                )}
                            >
                                {packageLabel}
                            </SummaryRow>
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
                            {data.per_partner !== '' && (
                                <SummaryRow
                                    label={t(
                                        'billing.package_coupons.field.per_partner',
                                    )}
                                >
                                    {data.per_partner}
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
                            <Button type="submit" disabled={processing}>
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
