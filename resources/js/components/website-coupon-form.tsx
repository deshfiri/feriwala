import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import WebsiteCouponPicker from '@/components/website-coupon-picker';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import AdminWebsiteCouponController from '@/actions/App/Http/Controllers/Admin/WebsiteCouponController';
import WebsiteCouponController from '@/actions/App/Http/Controllers/Erp/WebsiteCouponController';

/** The partner's coupon routes, or the same ones on the staff side. */
export type CouponApi =
    | typeof WebsiteCouponController
    | typeof AdminWebsiteCouponController;
import type {
    CouponChoice,
    WebsiteCouponChoices,
    WebsiteCouponRow,
    WebsiteCouponScope,
} from '@/types/website';

const SCOPES: WebsiteCouponScope[] = [
    'all',
    'categories',
    'products',
    'brands',
];

/**
 * A date with its time needs some 235px to be read whole, so where two would
 * not fit side by side each takes the whole line.
 */
const DATE_FIELD =
    '@max-[33rem]:sm:col-span-2 @min-[44rem]:@max-[51rem]:col-span-2';

type Props = {
    websiteId: string;
    /** Whose routes it saves through: the partner's, unless staff are editing. */
    api?: CouponApi;
    /** The coupon being changed; none makes a new one. */
    coupon: WebsiteCouponRow | null;
    choices: WebsiteCouponChoices;
    onDone: () => void;
};

/**
 * A coupon's form (D44), laid out as New order and checkout are (owner,
 * 2026-12-21): plain fields on the left, and on the right a summary that says
 * the coupon back as it is typed, with its switch and its button. An empty
 * limit says so in its own box, so no line of help is needed under it. The
 * server checks everything again, and keeps only what the website sells.
 */
export default function WebsiteCouponForm({
    websiteId,
    api = WebsiteCouponController,
    coupon,
    choices,
    onDone,
}: Props) {
    const { t } = useTranslation();
    // The chosen ones by name, for their tags; the form holds only their ids.
    // A category is named as the panel names it, with the one above it.
    const [picked, setPicked] = useState<
        Record<Exclude<WebsiteCouponScope, 'all'>, CouponChoice[]>
    >({
        products: coupon?.products ?? [],
        categories: (coupon?.categories ?? []).map(
            (item) =>
                choices.categories.find((option) => option.id === item.id) ??
                item,
        ),
        brands: coupon?.brands ?? [],
    });

    const form = useForm({
        code: coupon?.code ?? '',
        description: coupon?.description ?? '',
        type: coupon?.type ?? 'percent',
        value: coupon?.percent_off ?? coupon?.amount_off?.amount ?? '',
        min_order_amount: coupon?.min_order_amount?.amount ?? '',
        max_discount_amount: coupon?.max_discount_amount?.amount ?? '',
        applies_to: (coupon?.applies_to ?? 'all') as WebsiteCouponScope,
        include_subcategories: coupon?.include_subcategories ?? true,
        eligible_quantity: coupon?.eligible_quantity?.toString() ?? '',
        starts_at: coupon?.starts_at ?? '',
        expires_at: coupon?.expires_at ?? '',
        usage_limit: coupon?.usage_limit?.toString() ?? '',
        usage_limit_per_customer:
            coupon?.usage_limit_per_customer?.toString() ?? '',
        is_active: coupon?.is_active ?? true,
        products: (coupon?.products ?? []).map((item) => item.id),
        categories: (coupon?.categories ?? []).map((item) => item.id),
        brands: (coupon?.brands ?? []).map((item) => item.id),
    });
    const { data, setData, errors, processing } = form;
    const percent = data.type === 'percent';
    const scope = data.applies_to;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: onDone };

        if (coupon) {
            form.put(
                api.update.url({
                    website: websiteId,
                    coupon: coupon.id,
                }),
                options,
            );
        } else {
            form.post(api.store.url(websiteId), options);
        }
    };

    const pick = (next: CouponChoice[]) => {
        const kind = data.applies_to;

        if (kind === 'all') {
            return;
        }

        setPicked((current) => ({ ...current, [kind]: next }));
        setData(
            kind,
            next.map((item) => item.id),
        );
    };

    return (
        <form onSubmit={submit} className="@container">
            <div className="grid grid-cols-1 items-start gap-4 @min-[44rem]:grid-cols-[minmax(0,1fr)_16rem] @min-[50rem]:grid-cols-[minmax(0,1fr)_17rem] @min-[62rem]:grid-cols-[minmax(0,1fr)_21rem] @min-[62rem]:gap-6">
                <div className="min-w-0 space-y-4 @min-[62rem]:space-y-6">
                    <SectionCard
                        title={t('website.coupons.section.discount')}
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <TextField
                            label={t('website.coupons.field.code')}
                            error={errors.code}
                            required
                            value={data.code}
                            onValue={(value) =>
                                setData('code', value.toUpperCase())
                            }
                            placeholder="EID10"
                            maxLength={40}
                            autoComplete="off"
                            className="font-mono uppercase"
                        />
                        <TextField
                            label={t('website.coupons.field.description')}
                            error={errors.description}
                            value={data.description}
                            onValue={(value) => setData('description', value)}
                            placeholder={t('website.coupons.optional')}
                            maxLength={255}
                        />
                        <FormField
                            label={t('website.coupons.field.type')}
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
                                        {t('website.coupons.type.percent')}
                                    </option>
                                    <option value="fixed">
                                        {t('website.coupons.type.fixed')}
                                    </option>
                                </NativeSelect>
                            )}
                        </FormField>
                        <TextField
                            label={t(
                                percent
                                    ? 'website.coupons.field.value_percent'
                                    : 'website.coupons.field.value_fixed',
                            )}
                            error={errors.value}
                            required
                            unit={percent ? '%' : '৳'}
                            value={data.value}
                            onValue={(value) => setData('value', value)}
                            inputMode="decimal"
                        />
                        <FormField
                            label={t('website.coupons.field.applies_to')}
                            error={errors.applies_to}
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    value={scope}
                                    onChange={(event) =>
                                        setData(
                                            'applies_to',
                                            event.target
                                                .value as WebsiteCouponScope,
                                        )
                                    }
                                >
                                    {SCOPES.map((option) => (
                                        <option key={option} value={option}>
                                            {t(
                                                `website.coupons.scope.${option}`,
                                            )}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                        {scope !== 'all' && (
                            <>
                                <WebsiteCouponPicker
                                    // Each kind opens and searches on its own.
                                    key={scope}
                                    kind={scope}
                                    picked={picked[scope]}
                                    onChange={pick}
                                    {...(scope === 'products'
                                        ? {
                                              searchUrl:
                                                  api.products.url(websiteId),
                                          }
                                        : { options: choices[scope] })}
                                />
                                {scope === 'categories' &&
                                    choices.categories.length > 0 && (
                                        <label className="flex w-fit cursor-pointer items-center gap-2.5 text-sm sm:col-span-2">
                                            <input
                                                type="checkbox"
                                                className="accent-brand size-4"
                                                checked={
                                                    data.include_subcategories
                                                }
                                                onChange={(event) =>
                                                    setData(
                                                        'include_subcategories',
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            {t(
                                                'website.coupons.field.include_subcategories',
                                            )}
                                        </label>
                                    )}
                                <InputError
                                    message={errors[scope]}
                                    className="sm:col-span-2"
                                />
                            </>
                        )}
                    </SectionCard>

                    <SectionCard
                        title={t('website.coupons.section.limits')}
                        badge={
                            <StatusPill
                                tone="neutral"
                                label={t('website.coupons.optional')}
                            />
                        }
                        contentClassName="grid grid-cols-1 items-start gap-4 sm:grid-cols-2"
                    >
                        <FormField
                            label={t('website.coupons.field.starts_at')}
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
                            label={t('website.coupons.field.expires_at')}
                            error={errors.expires_at}
                            className={cn('min-w-0', DATE_FIELD)}
                        >
                            {(props) => (
                                <DateField
                                    {...props}
                                    time
                                    defaultTime="23:59"
                                    value={data.expires_at}
                                    onChange={(value) =>
                                        setData('expires_at', value)
                                    }
                                />
                            )}
                        </FormField>
                        <TextField
                            label={t('website.coupons.field.usage_limit')}
                            error={errors.usage_limit}
                            type="number"
                            min={1}
                            value={data.usage_limit}
                            onValue={(value) => setData('usage_limit', value)}
                            placeholder={t('website.coupons.empty_limit.uses')}
                        />
                        <TextField
                            label={t('website.coupons.field.per_customer')}
                            error={errors.usage_limit_per_customer}
                            type="number"
                            min={1}
                            value={data.usage_limit_per_customer}
                            onValue={(value) =>
                                setData('usage_limit_per_customer', value)
                            }
                            placeholder={t('website.coupons.empty_limit.uses')}
                        />
                        <TextField
                            label={t('website.coupons.field.min_order')}
                            error={errors.min_order_amount}
                            unit="৳"
                            value={data.min_order_amount}
                            onValue={(value) =>
                                setData('min_order_amount', value)
                            }
                            inputMode="decimal"
                            placeholder={t(
                                'website.coupons.empty_limit.minimum',
                            )}
                        />
                        {percent && (
                            <TextField
                                label={t('website.coupons.field.max_discount')}
                                error={errors.max_discount_amount}
                                unit="৳"
                                value={data.max_discount_amount}
                                onValue={(value) =>
                                    setData('max_discount_amount', value)
                                }
                                inputMode="decimal"
                                placeholder={t(
                                    'website.coupons.empty_limit.maximum',
                                )}
                            />
                        )}
                        {scope !== 'all' && (
                            <TextField
                                label={t(
                                    'website.coupons.field.eligible_quantity',
                                )}
                                error={errors.eligible_quantity}
                                type="number"
                                min={1}
                                value={data.eligible_quantity}
                                onValue={(value) =>
                                    setData('eligible_quantity', value)
                                }
                                placeholder={t(
                                    'website.coupons.empty_limit.pieces',
                                )}
                            />
                        )}
                    </SectionCard>
                </div>

                <aside className="min-w-0 @min-[44rem]:sticky @min-[44rem]:top-20">
                    <SectionCard
                        title={t('website.coupons.section.summary')}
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
                                {data.code || t('website.coupons.your_code')}
                            </p>
                            {data.value !== '' && (
                                <p className="text-brand mt-0.5 text-sm font-medium">
                                    {t(
                                        percent
                                            ? 'website.coupons.off_percent'
                                            : 'website.coupons.off_amount',
                                        { value: data.value },
                                    )}
                                </p>
                            )}
                        </div>

                        <dl className="space-y-2.5 text-sm">
                            <SummaryRow
                                label={t('website.coupons.field.applies_to')}
                            >
                                {t(`website.coupons.scope.${scope}`)}
                                {scope !== 'all' && ` (${data[scope].length})`}
                            </SummaryRow>
                            {data.min_order_amount !== '' && (
                                <SummaryRow
                                    label={t('website.coupons.field.min_order')}
                                >
                                    ৳{data.min_order_amount}
                                </SummaryRow>
                            )}
                            {percent && data.max_discount_amount !== '' && (
                                <SummaryRow
                                    label={t(
                                        'website.coupons.field.max_discount',
                                    )}
                                >
                                    ৳{data.max_discount_amount}
                                </SummaryRow>
                            )}
                            {data.usage_limit !== '' && (
                                <SummaryRow
                                    label={t(
                                        'website.coupons.field.usage_limit',
                                    )}
                                >
                                    {data.usage_limit}
                                </SummaryRow>
                            )}
                            {data.usage_limit_per_customer !== '' && (
                                <SummaryRow
                                    label={t(
                                        'website.coupons.field.per_customer',
                                    )}
                                >
                                    {data.usage_limit_per_customer}
                                </SummaryRow>
                            )}
                            {data.starts_at !== '' && (
                                <SummaryRow
                                    label={t('website.coupons.field.starts_at')}
                                >
                                    {moment(data.starts_at)}
                                </SummaryRow>
                            )}
                            <SummaryRow
                                label={t('website.coupons.field.expires_at')}
                            >
                                {data.expires_at === ''
                                    ? t('website.coupons.empty_limit.end')
                                    : moment(data.expires_at)}
                            </SummaryRow>
                        </dl>

                        <div className="flex items-center justify-between gap-3 border-t pt-4 text-sm font-medium">
                            {t('website.coupons.field.active')}
                            <ToggleSwitch
                                checked={data.is_active}
                                label={t('website.coupons.field.active')}
                                onCheckedChange={(checked) =>
                                    setData('is_active', checked)
                                }
                            />
                        </div>

                        <InputError
                            message={(errors as Record<string, string>).website}
                        />

                        <div className="grid gap-2">
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                {t(
                                    coupon
                                        ? 'website.coupons.save'
                                        : 'website.coupons.create',
                                )}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={onDone}
                            >
                                {t('website.coupons.cancel')}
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
