import { useForm } from '@inertiajs/react';
import { Box, Clock, Search, Tag, Trash2 } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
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
                            api={api}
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

/** One panel of the form: Banij's own panel, with its icon beside the title. */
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
        <SectionCard
            title={title}
            description={description}
            contentClassName="space-y-4"
            leading={
                <span className="bg-brand-subtle text-brand grid size-9 shrink-0 place-items-center rounded-lg">
                    <Icon aria-hidden="true" className="size-4" />
                </span>
            }
        >
            {children}
        </SectionCard>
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
        <label className="hover:bg-muted/60 flex cursor-pointer items-center gap-2.5 rounded-md px-2 py-1.5 text-sm">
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
            <legend className="mb-1.5 text-sm font-medium">{title}</legend>
            <div className="border-border grid max-h-56 gap-0.5 overflow-y-auto rounded-lg border p-2 sm:grid-cols-2">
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

/** A product's photo, contained in a square tile; its first letter without one. */
function Thumb({
    item,
    size = 'size-10',
}: {
    item: CouponChoice;
    size?: string;
}) {
    return item.image ? (
        <img
            src={item.image}
            alt=""
            loading="lazy"
            className={cn(
                'bg-muted shrink-0 rounded-md border object-cover',
                size,
            )}
        />
    ) : (
        <span
            aria-hidden="true"
            className={cn(
                'bg-muted text-muted-foreground grid shrink-0 place-items-center rounded-md border text-sm font-semibold uppercase',
                size,
            )}
        >
            {item.name.trim().charAt(0) || '·'}
        </span>
    );
}

/**
 * Search the website's own products and keep the chosen ones in a list, the
 * way the New order page picks products: a search with photos, and each pick
 * as a row that can be taken off again.
 */
function ProductPicker({
    websiteId,
    api,
    picked,
    onChange,
}: {
    websiteId: string;
    api: CouponApi;
    picked: CouponChoice[];
    onChange: (next: CouponChoice[]) => void;
}) {
    const { t } = useTranslation();
    const inputId = useId();
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<CouponChoice[] | null>(null);
    const [active, setActive] = useState(0);

    useEffect(() => {
        if (term.trim() === '') {
            setResults(null);

            return;
        }

        let stale = false;
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    api.products.url(websiteId, {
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
                    setActive(0);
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
    }, [term, websiteId, api]);

    const shown =
        results === null
            ? null
            : results.filter(
                  (item) => !picked.some((chosen) => chosen.id === item.id),
              );

    const choose = (item: CouponChoice) => {
        onChange([...picked, item]);
        setTerm('');
        setResults(null);
    };

    return (
        <div className="space-y-3">
            <div className="relative">
                <label htmlFor={inputId} className="sr-only">
                    {t('website.coupons.field.search')}
                </label>
                <Search
                    aria-hidden="true"
                    className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                />
                <Input
                    id={inputId}
                    className="h-10 pl-9"
                    value={term}
                    placeholder={t('website.coupons.field.search')}
                    autoComplete="off"
                    onChange={(event) => setTerm(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'ArrowDown' && shown) {
                            event.preventDefault();
                            setActive((index) =>
                                Math.min(index + 1, shown.length - 1),
                            );
                        } else if (event.key === 'ArrowUp') {
                            event.preventDefault();
                            setActive((index) => Math.max(index - 1, 0));
                        } else if (event.key === 'Enter') {
                            // Enter picks; it must never save the coupon.
                            event.preventDefault();

                            if (shown && shown[active]) {
                                choose(shown[active]);
                            }
                        } else if (event.key === 'Escape') {
                            setTerm('');
                        }
                    }}
                    data-test="coupon-product-search"
                />

                {shown !== null && (
                    <ul
                        role="listbox"
                        className="bg-popover text-popover-foreground absolute top-full z-50 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border p-1 shadow-md"
                    >
                        {shown.length === 0 && (
                            <li className="text-muted-foreground px-3 py-2 text-sm">
                                {t('website.coupons.none_found')}
                            </li>
                        )}
                        {shown.map((item, index) => (
                            <li
                                key={item.id}
                                role="option"
                                aria-selected={index === active}
                            >
                                <button
                                    type="button"
                                    className={cn(
                                        'flex w-full items-center gap-3 rounded-md px-2 py-1.5 text-left',
                                        index === active
                                            ? 'bg-accent'
                                            : 'hover:bg-muted',
                                    )}
                                    onMouseEnter={() => setActive(index)}
                                    onClick={() => choose(item)}
                                >
                                    <Thumb item={item} />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium">
                                            {item.name}
                                        </span>
                                        {item.sku && (
                                            <span className="text-muted-foreground block truncate font-mono text-xs">
                                                {item.sku}
                                            </span>
                                        )}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {picked.length === 0 ? (
                <p className="text-muted-foreground bg-surface-subtle rounded-lg border border-dashed px-4 py-5 text-center text-sm">
                    {t('website.coupons.no_products_picked')}
                </p>
            ) : (
                <ul
                    className="divide-y rounded-lg border"
                    data-test="coupon-products"
                >
                    {picked.map((item) => (
                        <li
                            key={item.id}
                            className="flex items-center gap-3 px-3 py-2.5"
                        >
                            <Thumb item={item} size="size-11" />
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm font-medium">
                                    {item.name}
                                </p>
                                {item.sku && (
                                    <p className="text-muted-foreground truncate font-mono text-xs">
                                        {item.sku}
                                    </p>
                                )}
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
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
                                <Trash2 aria-hidden="true" />
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
