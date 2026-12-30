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
import InputError from '@/components/input-error';
import WebsiteCouponPicker from '@/components/website-coupon-picker';
import { useTranslation } from '@/hooks/use-translation';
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

type Props = {
    websiteId: string;
    /** Said under the title of a new coupon: whose shop it is for. */
    websiteName?: string;
    /** Whose routes it saves through: the partner's, unless staff are editing. */
    api?: CouponApi;
    /** The coupon being changed; none makes a new one. */
    coupon: WebsiteCouponRow | null;
    choices: WebsiteCouponChoices;
    open: boolean;
    onClose: () => void;
};

/**
 * A website coupon's form (D44) in the side panel every coupon shares (owner,
 * 2026-12-25): its details, the discount, where it works, then its dates and
 * limits. The products, categories or brands to pick, and the most pieces,
 * show only when the coupon is kept to some. The server checks everything
 * again, and keeps only what the website sells.
 */
export default function WebsiteCouponForm({
    websiteId,
    websiteName,
    api = WebsiteCouponController,
    coupon,
    choices,
    open,
    onClose,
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

    const submit = () => {
        // The list behind keeps its search and filter, its rows come back
        // fresh, and the panel closes once it is saved.
        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        };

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
        <CouponFormSidebar
            open={open}
            onClose={onClose}
            editing={coupon !== null}
            description={coupon?.code ?? websiteName}
            dirty={form.isDirty}
            processing={processing}
            errors={errors}
            onSubmit={submit}
        >
            <CouponFormSection title={t('website.coupons.section.details')}>
                <TextField
                    label={t('website.coupons.field.code')}
                    error={errors.code}
                    required
                    value={data.code}
                    onValue={(value) => setData('code', value.toUpperCase())}
                    placeholder="EID10"
                    maxLength={40}
                    autoComplete="off"
                    className="font-mono uppercase"
                    autoFocus={coupon === null}
                />
                <TextField
                    label={t('website.coupons.field.description')}
                    error={errors.description}
                    value={data.description}
                    onValue={(value) => setData('description', value)}
                    placeholder={t('website.coupons.optional')}
                    maxLength={255}
                />
                <CouponSwitchRow
                    label={t('website.coupons.field.active')}
                    checked={data.is_active}
                    onChange={(checked) => setData('is_active', checked)}
                    className="@min-[30rem]:col-span-2"
                    data-test="coupon-active"
                />
                <InputError
                    message={(errors as Record<string, string>).website}
                    className="@min-[30rem]:col-span-2"
                />
            </CouponFormSection>

            <CouponFormSection title={t('website.coupons.section.discount')}>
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
                                    event.target.value as 'percent' | 'fixed',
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
                    placeholder={percent ? '10' : '0.00'}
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
                        placeholder={t('website.coupons.empty_limit.maximum')}
                    />
                )}
                <TextField
                    label={t('website.coupons.field.min_order')}
                    error={errors.min_order_amount}
                    unit="৳"
                    value={data.min_order_amount}
                    onValue={(value) => setData('min_order_amount', value)}
                    inputMode="decimal"
                    placeholder={t('website.coupons.empty_limit.minimum')}
                />
            </CouponFormSection>

            <CouponFormSection title={t('website.coupons.section.where')}>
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
                                    event.target.value as WebsiteCouponScope,
                                )
                            }
                        >
                            {SCOPES.map((option) => (
                                <option key={option} value={option}>
                                    {t(`website.coupons.scope.${option}`)}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </FormField>
                {scope !== 'all' && (
                    <>
                        <TextField
                            label={t('website.coupons.field.eligible_quantity')}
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
                        <WebsiteCouponPicker
                            // Each kind opens and searches on its own.
                            key={scope}
                            kind={scope}
                            picked={picked[scope]}
                            onChange={pick}
                            {...(scope === 'products'
                                ? { searchUrl: api.products.url(websiteId) }
                                : { options: choices[scope] })}
                        />
                        {scope === 'categories' &&
                            choices.categories.length > 0 && (
                                <label className="flex w-fit cursor-pointer items-center gap-2.5 text-sm @min-[30rem]:col-span-2">
                                    <input
                                        type="checkbox"
                                        className="accent-brand size-4"
                                        checked={data.include_subcategories}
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
                            className="@min-[30rem]:col-span-2"
                        />
                    </>
                )}
            </CouponFormSection>

            <CouponFormSection
                title={t('website.coupons.section.schedule')}
                optional
            >
                <FormField
                    label={t('website.coupons.field.starts_at')}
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
                    label={t('website.coupons.field.expires_at')}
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
            </CouponFormSection>
        </CouponFormSidebar>
    );
}
