import { useForm } from '@inertiajs/react';
import { Box, Clock, Search, Tag, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import WebsiteCouponController from '@/actions/App/Http/Controllers/Erp/WebsiteCouponController';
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
    coupon,
    choices,
    onDone,
}: Props) {
    const { t } = useTranslation();
    const [products, setProducts] = useState<CouponChoice[]>(
        coupon?.products ?? [],
    );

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
                WebsiteCouponController.update.url({
                    website: websiteId,
                    coupon: coupon.id,
                }),
                options,
            );
        } else {
            form.post(WebsiteCouponController.store.url(websiteId), options);
        }
    };

    const pickProducts = (next: CouponChoice[]) => {
        setProducts(next);
        setData(
            'products',
            next.map((item) => item.id),
        );
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <Section icon={Tag} title={t('website.coupons.section.basics')}>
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
            </Section>

            <Section
                icon={Box}
                title={t('website.coupons.section.scope')}
                description={t('website.coupons.section.scope_help')}
            >
                <div
                    className="grid grid-cols-2 gap-2.5 lg:grid-cols-4"
                    role="radiogroup"
                    aria-label={t('website.coupons.section.scope')}
                >
                    {SCOPES.map((scope) => (
                        <label
                            key={scope}
                            className={cn(
                                'border-border flex cursor-pointer flex-col items-center gap-1.5 rounded-lg border-[1.5px] p-3.5 text-center text-sm',
                                data.applies_to === scope &&
                                    'border-primary bg-primary/5',
                            )}
                        >
                            <input
                                type="radio"
                                name="applies_to"
                                value={scope}
                                checked={data.applies_to === scope}
                                onChange={() => setData('applies_to', scope)}
                            />
                            <span>
                                <span className="block font-semibold">
                                    {t(`website.coupons.scope.${scope}`)}
                                </span>
                                <span className="text-muted-foreground text-xs">
                                    {t(`website.coupons.scope.${scope}_help`)}
                                </span>
                            </span>
                        </label>
                    ))}
                </div>

                {data.applies_to === 'products' && (
                    <>
                        <ProductPicker
                            websiteId={websiteId}
                            picked={products}
                            onChange={pickProducts}
                        />
                        <InputError message={errors.products} />
                    </>
                )}

                {data.applies_to === 'categories' && (
                    <>
                        {choices.categories.length === 0 && (
                            <p className="text-muted-foreground text-sm">
                                {t('website.coupons.no_categories')}
                            </p>
                        )}
                        <CheckList
                            title={t('website.coupons.field.categories')}
                            options={choices.categories}
                            picked={data.categories}
                            onChange={(next) => setData('categories', next)}
                        />
                        {choices.categories.length > 0 && (
                            <Check
                                label={t(
                                    'website.coupons.field.include_subcategories',
                                )}
                                checked={data.include_subcategories}
                                onChange={(checked) =>
                                    setData('include_subcategories', checked)
                                }
                            />
                        )}
                        <InputError message={errors.categories} />
                    </>
                )}

                {data.applies_to === 'brands' && (
                    <>
                        {choices.brands.length === 0 && (
                            <p className="text-muted-foreground text-sm">
                                {t('website.coupons.no_brands')}
                            </p>
                        )}
                        <CheckList
                            title={t('website.coupons.scope.brands')}
                            options={choices.brands}
                            picked={data.brands}
                            onChange={(next) => setData('brands', next)}
                        />
                        <InputError message={errors.brands} />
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
            </Section>

            <Section icon={Clock} title={t('website.coupons.section.usage')}>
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
            </Section>

            <InputError message={(errors as Record<string, string>).website} />

            <div className="flex flex-row-reverse justify-end gap-2">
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

/** One card of the form, with its icon and title, as DF Commerce groups them. */
function Section({
    icon: Icon,
    title,
    description,
    children,
}: {
    icon: LucideIcon;
    title: string;
    description?: string;
    children: ReactNode;
}) {
    return (
        <section className="bg-card overflow-hidden rounded-xl border">
            <header className="flex items-start gap-3 border-b px-5 py-4">
                <span className="bg-primary/10 text-primary grid size-8 shrink-0 place-items-center rounded-lg">
                    <Icon aria-hidden="true" className="size-4" />
                </span>
                <div>
                    <h2 className="text-sm leading-8 font-semibold">{title}</h2>
                    {description && (
                        <p className="text-muted-foreground text-xs">
                            {description}
                        </p>
                    )}
                </div>
            </header>
            <div className="space-y-4 p-5">{children}</div>
        </section>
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
        <label className="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
            />
            {label}
        </label>
    );
}

function CheckList({
    title,
    options,
    picked,
    onChange,
}: {
    title: string;
    options: CouponChoice[];
    picked: string[];
    onChange: (next: string[]) => void;
}) {
    if (options.length === 0) {
        return null;
    }

    return (
        <fieldset>
            <legend className="mb-1 text-xs font-medium">{title}</legend>
            <div className="border-border grid max-h-48 gap-1.5 overflow-y-auto rounded-lg border p-3 sm:grid-cols-2">
                {options.map((option) => (
                    <Check
                        key={option.id}
                        label={option.name}
                        checked={picked.includes(option.id)}
                        onChange={(checked) =>
                            onChange(
                                checked
                                    ? [...picked, option.id]
                                    : picked.filter((id) => id !== option.id),
                            )
                        }
                    />
                ))}
            </div>
        </fieldset>
    );
}

/** Search the website's own products, and keep the chosen ones as chips. */
function ProductPicker({
    websiteId,
    picked,
    onChange,
}: {
    websiteId: string;
    picked: CouponChoice[];
    onChange: (next: CouponChoice[]) => void;
}) {
    const { t } = useTranslation();
    const inputId = useId();
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<CouponChoice[] | null>(null);

    useEffect(() => {
        if (term.trim() === '') {
            return;
        }

        let stale = false;
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    WebsiteCouponController.products.url(websiteId, {
                        query: { q: term },
                    }),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                    },
                );
                const body = (await response.json()) as {
                    data?: CouponChoice[];
                };

                if (!stale) {
                    setResults(body.data ?? []);
                }
            } catch {
                if (!stale) {
                    setResults([]);
                }
            }
        }, 250);

        return () => {
            stale = true;
            window.clearTimeout(timer);
        };
    }, [term, websiteId]);

    const shown =
        term.trim() === '' || results === null
            ? null
            : results.filter(
                  (item) => !picked.some((chosen) => chosen.id === item.id),
              );

    return (
        <div className="space-y-2">
            <label htmlFor={inputId} className="sr-only">
                {t('website.coupons.field.search')}
            </label>
            <div className="relative">
                <Search
                    aria-hidden="true"
                    className="text-muted-foreground absolute top-2.5 left-3 size-4"
                />
                <Input
                    id={inputId}
                    className="pl-9"
                    value={term}
                    placeholder={t('website.coupons.field.search')}
                    autoComplete="off"
                    onChange={(event) => setTerm(event.target.value)}
                    onKeyDown={(event) => {
                        // Enter searches; it must not save the coupon.
                        if (event.key === 'Enter') {
                            event.preventDefault();
                        }
                    }}
                />
            </div>

            {shown !== null && (
                <ul className="border-border max-h-48 overflow-y-auto rounded-lg border">
                    {shown.length === 0 && (
                        <li className="text-muted-foreground px-3 py-2 text-sm">
                            {t('website.coupons.none_found')}
                        </li>
                    )}
                    {shown.map((item) => (
                        <li key={item.id}>
                            <button
                                type="button"
                                className="hover:bg-muted w-full px-3 py-2 text-left text-sm"
                                onClick={() => {
                                    onChange([...picked, item]);
                                    setTerm('');
                                }}
                            >
                                {item.name}{' '}
                                <span className="text-muted-foreground text-xs">
                                    {item.sku}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {picked.length > 0 && (
                <ul className="flex flex-wrap gap-2">
                    {picked.map((item) => (
                        <li
                            key={item.id}
                            className="bg-muted flex items-center gap-1 rounded-full py-1 pr-1 pl-3 text-xs"
                        >
                            {item.name}
                            <button
                                type="button"
                                className="hover:bg-background rounded-full p-1"
                                aria-label={t('website.coupons.remove_item', {
                                    name: item.name,
                                })}
                                onClick={() =>
                                    onChange(
                                        picked.filter(
                                            (chosen) => chosen.id !== item.id,
                                        ),
                                    )
                                }
                            >
                                <X aria-hidden="true" className="size-3" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
