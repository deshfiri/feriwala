import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import ChoiceGroup from '@/components/forms/choice-group';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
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
    /** Whose routes it saves through: the partner's, unless staff are editing. */
    api?: CouponApi;
    /** The coupon being changed; none makes a new one. */
    coupon: WebsiteCouponRow | null;
    choices: WebsiteCouponChoices;
    onDone: () => void;
};

/**
 * A coupon's form (D44), in three parts: what it takes off, what it applies
 * to, and its dates and limits. The server checks everything again, and keeps
 * only what the website sells.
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
        <form onSubmit={submit} className="space-y-4">
            <SectionCard
                title={t('website.coupons.section.basics')}
                contentClassName="space-y-4"
            >
                <div className="grid items-start gap-4 sm:grid-cols-2">
                    <FormField
                        label={t('website.coupons.field.code')}
                        hint={t('website.coupons.field.code_help')}
                        error={errors.code}
                        required
                    >
                        {(props) => (
                            <Input
                                {...props}
                                value={data.code}
                                maxLength={40}
                                autoComplete="off"
                                className="font-mono uppercase"
                                onChange={(event) =>
                                    setData(
                                        'code',
                                        event.target.value.toUpperCase(),
                                    )
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.coupons.field.description')}
                        error={errors.description}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                value={data.description}
                                maxLength={255}
                                onChange={(event) =>
                                    setData('description', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                </div>
                <div className="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-4">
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
                    <FormField
                        label={t(
                            percent
                                ? 'website.coupons.field.value_percent'
                                : 'website.coupons.field.value_fixed',
                        )}
                        error={errors.value}
                        required
                    >
                        {(props) => (
                            <Input
                                {...props}
                                inputMode="decimal"
                                value={data.value}
                                onChange={(event) =>
                                    setData('value', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.coupons.field.min_order')}
                        hint={t('website.coupons.field.min_order_help')}
                        error={errors.min_order_amount}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                inputMode="decimal"
                                value={data.min_order_amount}
                                onChange={(event) =>
                                    setData(
                                        'min_order_amount',
                                        event.target.value,
                                    )
                                }
                            />
                        )}
                    </FormField>
                    {percent && (
                        <FormField
                            label={t('website.coupons.field.max_discount')}
                            hint={t('website.coupons.field.max_discount_help')}
                            error={errors.max_discount_amount}
                        >
                            {(props) => (
                                <Input
                                    {...props}
                                    inputMode="decimal"
                                    value={data.max_discount_amount}
                                    onChange={(event) =>
                                        setData(
                                            'max_discount_amount',
                                            event.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>
                    )}
                </div>
            </SectionCard>

            <SectionCard
                title={t('website.coupons.section.scope')}
                contentClassName="space-y-4"
            >
                <ChoiceGroup<WebsiteCouponScope>
                    name="applies_to"
                    label={t('website.coupons.section.scope')}
                    labelHidden
                    columns={4}
                    choices={SCOPES.map((scope) => ({
                        value: scope,
                        label: t(`website.coupons.scope.${scope}`),
                    }))}
                    value={data.applies_to}
                    onChange={(scope) => setData('applies_to', scope)}
                />

                {data.applies_to !== 'all' && (
                    <>
                        <WebsiteCouponPicker
                            // Each kind opens and searches on its own.
                            key={data.applies_to}
                            kind={data.applies_to}
                            picked={picked[data.applies_to]}
                            onChange={pick}
                            {...(data.applies_to === 'products'
                                ? { searchUrl: api.products.url(websiteId) }
                                : { options: choices[data.applies_to] })}
                        />
                        {data.applies_to === 'categories' &&
                            choices.categories.length > 0 && (
                                <Check
                                    label={t(
                                        'website.coupons.field.include_subcategories',
                                    )}
                                    checked={data.include_subcategories}
                                    onChange={(checked) =>
                                        setData(
                                            'include_subcategories',
                                            checked,
                                        )
                                    }
                                />
                            )}
                        <InputError message={errors[data.applies_to]} />
                    </>
                )}

                {data.applies_to !== 'all' && (
                    <FormField
                        label={t('website.coupons.field.eligible_quantity')}
                        hint={t('website.coupons.field.eligible_quantity_help')}
                        error={errors.eligible_quantity}
                        className="sm:max-w-xs"
                    >
                        {(props) => (
                            <Input
                                {...props}
                                type="number"
                                min={1}
                                value={data.eligible_quantity}
                                onChange={(event) =>
                                    setData(
                                        'eligible_quantity',
                                        event.target.value,
                                    )
                                }
                            />
                        )}
                    </FormField>
                )}
            </SectionCard>

            <SectionCard
                title={t('website.coupons.section.usage')}
                contentClassName="space-y-4"
            >
                <div className="grid items-start gap-4 sm:grid-cols-2">
                    <FormField
                        label={t('website.coupons.field.starts_at')}
                        error={errors.starts_at}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                type="datetime-local"
                                value={data.starts_at}
                                onChange={(event) =>
                                    setData('starts_at', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.coupons.field.expires_at')}
                        error={errors.expires_at}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                type="datetime-local"
                                value={data.expires_at}
                                onChange={(event) =>
                                    setData('expires_at', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.coupons.field.usage_limit')}
                        hint={t('website.coupons.field.usage_limit_help')}
                        error={errors.usage_limit}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                type="number"
                                min={1}
                                value={data.usage_limit}
                                onChange={(event) =>
                                    setData('usage_limit', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.coupons.field.per_customer')}
                        hint={t('website.coupons.field.per_customer_help')}
                        error={errors.usage_limit_per_customer}
                    >
                        {(props) => (
                            <Input
                                {...props}
                                type="number"
                                min={1}
                                value={data.usage_limit_per_customer}
                                onChange={(event) =>
                                    setData(
                                        'usage_limit_per_customer',
                                        event.target.value,
                                    )
                                }
                            />
                        )}
                    </FormField>
                </div>
                <Check
                    label={t('website.coupons.field.active')}
                    checked={data.is_active}
                    onChange={(checked) => setData('is_active', checked)}
                />
            </SectionCard>

            <InputError message={(errors as Record<string, string>).website} />

            <div className="flex flex-row-reverse justify-end gap-2 max-sm:*:flex-1">
                <Button type="button" variant="outline" onClick={onDone}>
                    {t('website.coupons.cancel')}
                </Button>
                <Button type="submit" disabled={processing}>
                    {processing && <Spinner />}
                    {t(
                        coupon
                            ? 'website.coupons.save'
                            : 'website.coupons.create',
                    )}
                </Button>
            </div>
        </form>
    );
}

function Check({
    label,
    checked,
    onChange,
}: {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <label className="flex w-fit cursor-pointer items-center gap-2.5 text-sm">
            <input
                type="checkbox"
                className="accent-brand size-4"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
            />
            {label}
        </label>
    );
}
