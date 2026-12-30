import { Scale } from '@/components/icons';
import EditCard, { EditForm } from '@/components/edit-card';
import { Form, Head } from '@inertiajs/react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import WebsitePricingController from '@/actions/App/Http/Controllers/Admin/WebsitePricingController';
import type { Money } from '@/lib/money';
import { index } from '@/routes/admin/website-pricing';
import type { Column, Paginator } from '@/types';

type Rule = {
    id: string;
    product: { name: string; sku: string } | null;
    package: string | null;
    allows_user_pricing: boolean;
    minimum: Money | null;
    maximum: Money | null;
    suggested: Money | null;
    max_margin_percent: number | null;
    locked_fields: string[];
    effective_from: string;
    effective_to: string | null;
};

type Props = {
    rules: Paginator<Rule>;
    lockable_fields: { value: string; label: string }[];
    packages: { value: string; label: string }[];
};

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-9 w-full rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * What partners may charge for what they sell (§15.1, P5-5).
 *
 * Rules are opened and closed, never edited: a bound that changed in place
 * would rewrite what a partner was allowed to charge last month.
 */
export default function WebsitePricing({
    rules,
    lockable_fields: lockableFields,
    packages,
}: Props) {
    const { t, locale } = useTranslation();

    const columns: Column<Rule>[] = [
        {
            key: 'scope',
            header: t('website.pricing.columns.scope'),
            card: 'title',
            cell: (row) => (
                <div className="min-w-0 space-y-1">
                    <div className="truncate text-sm">
                        {row.product
                            ? `${row.product.name} (${row.product.sku})`
                            : t('website.pricing.every_product')}
                    </div>
                    <div className="text-muted-foreground text-xs">
                        {row.package ?? t('website.pricing.every_package')}
                    </div>
                </div>
            ),
        },
        {
            key: 'bounds',
            header: t('website.pricing.columns.bounds'),
            cell: (row) => (
                <div className="space-y-1 text-xs">
                    {row.minimum && (
                        <div>
                            {t('website.pricing.minimum')}:{' '}
                            <MoneyAmount amount={row.minimum} />
                        </div>
                    )}
                    {row.maximum && (
                        <div>
                            {t('website.pricing.maximum')}:{' '}
                            <MoneyAmount amount={row.maximum} />
                        </div>
                    )}
                    {row.max_margin_percent !== null && (
                        <div className="text-muted-foreground">
                            {t('website.pricing.margin', {
                                percent: String(row.max_margin_percent),
                            })}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'pricing',
            header: t('website.pricing.columns.pricing'),
            card: 'badge',
            cell: (row) => (
                <div className="space-y-1">
                    <StatusPill
                        tone={row.allows_user_pricing ? 'success' : 'warning'}
                        label={
                            row.allows_user_pricing
                                ? t('website.pricing.partner_prices')
                                : t('website.pricing.fixed')
                        }
                    />
                    {row.locked_fields.length > 0 && (
                        <div className="text-muted-foreground text-xs">
                            {t('website.pricing.locked', {
                                fields: row.locked_fields.join(', '),
                            })}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'window',
            header: t('website.pricing.columns.window'),
            priority: 'secondary',
            cell: (row) => (
                <div className="text-muted-foreground space-y-1 text-xs">
                    <div>
                        {new Date(row.effective_from).toLocaleDateString(
                            locale,
                        )}
                    </div>
                    <div>
                        {row.effective_to
                            ? new Date(row.effective_to).toLocaleDateString(
                                  locale,
                              )
                            : t('website.pricing.open_ended')}
                    </div>
                </div>
            ),
        },
        {
            key: 'actions',
            header: t('website.pricing.columns.actions'),
            card: 'actions',
            cell: (row) =>
                row.effective_to ? null : (
                    <Form
                        {...WebsitePricingController.close.form(row.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <ConfirmButton
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                            >
                                {t('website.pricing.close')}
                            </ConfirmButton>
                        )}
                    </Form>
                ),
        },
    ];

    return (
        <>
            <Head title={t('website.pricing.title')} />

            <PageContainer>
                <PageHeader
                    title={t('website.pricing.title')}
                    info={t('website.pricing.description')}
                />

                <EditCard
                    adding
                    title={t('website.pricing.open_title')}
                    info={t('website.pricing.open_hint')}
                >
                    <EditForm
                        {...WebsitePricingController.store.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField
                                        label={t('website.pricing.product')}
                                        description={t(
                                            'website.pricing.product_hint',
                                        )}
                                        error={errors.product}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="product"
                                                maxLength={26}
                                                placeholder={t(
                                                    'placeholder.every_product',
                                                )}
                                            />
                                        )}
                                    </FormField>

                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="rule-package">
                                            {t('website.pricing.package')}
                                        </Label>
                                        <select
                                            id="rule-package"
                                            name="package"
                                            className={selectClass}
                                        >
                                            <option value="">
                                                {t(
                                                    'website.pricing.every_package',
                                                )}
                                            </option>
                                            {packages.map((option) => (
                                                <option
                                                    key={option.value}
                                                    value={option.value}
                                                >
                                                    {option.label}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError message={errors.package} />
                                    </div>

                                    <MoneyInput
                                        id="rule-min-price"
                                        name="min_price"
                                        label={t('website.pricing.minimum')}
                                        error={errors.min_price}
                                    />

                                    <MoneyInput
                                        id="rule-max-price"
                                        name="max_price"
                                        label={t('website.pricing.maximum')}
                                        error={errors.max_price}
                                    />

                                    <MoneyInput
                                        id="rule-suggested-price"
                                        name="suggested_price"
                                        label={t('website.pricing.suggested')}
                                        error={errors.suggested_price}
                                    />

                                    <FormField
                                        label={t(
                                            'website.pricing.margin_percent',
                                        )}
                                        error={errors.max_margin_percent}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="max_margin_percent"
                                                type="number"
                                                min={0}
                                                max={1000}
                                                placeholder={t(
                                                    'placeholder.example',
                                                    { value: '20' },
                                                )}
                                            />
                                        )}
                                    </FormField>

                                    <FormField
                                        label={t('website.pricing.from')}
                                        error={errors.effective_from}
                                        required
                                    >
                                        {(field) => (
                                            <DateField
                                                {...field}
                                                name="effective_from"
                                                required
                                            />
                                        )}
                                    </FormField>
                                </div>

                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="allows_user_pricing"
                                        value="1"
                                        defaultChecked
                                    />
                                    {t('website.pricing.allows_user_pricing')}
                                </label>

                                <fieldset className="space-y-2">
                                    <legend className="text-sm font-medium">
                                        {t('website.pricing.lock_fields')}
                                    </legend>
                                    <div className="flex flex-wrap gap-3">
                                        {lockableFields.map((field) => (
                                            <label
                                                key={field.value}
                                                className="flex items-center gap-2 text-sm"
                                            >
                                                <input
                                                    type="checkbox"
                                                    name="locked_fields[]"
                                                    value={field.value}
                                                />
                                                {field.label}
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="w-full sm:w-auto"
                                >
                                    {processing && <Spinner />}
                                    {t('website.pricing.open_rule')}
                                </Button>
                            </>
                        )}
                    </EditForm>
                </EditCard>

                <DataTable
                    columns={columns}
                    paginator={rules}
                    rowKey={(row) => row.id}
                    caption={t('website.pricing.title')}
                    searchable={false}
                    onlyReload={['rules']}
                    // On a phone each rule is the list's own card, built from
                    // the columns above: its bounds, its window and the way
                    // to close it, as the table shows them.
                    emptyState={
                        <EmptyState
                            icon={Scale}
                            title={t('website.pricing.empty')}
                            description={t('website.pricing.empty_help')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

WebsitePricing.layout = {
    breadcrumbs: [
        {
            title: 'nav.website_pricing',
            href: index(),
        },
    ],
};
