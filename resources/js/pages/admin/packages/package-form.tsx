import { useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Plus, Sparkles, X } from 'lucide-react';
import PackageController from '@/actions/App/Http/Controllers/Admin/PackageController';
import CouponFormSidebar, {
    CouponFormSection,
    CouponSwitchRow,
    CouponTextField,
} from '@/components/coupons/coupon-form-sidebar';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import PackageCard from '@/components/packages/package-card';
import {
    automaticCardLines,
    type EditorFeatures,
} from '@/components/packages/package-card-lines';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type {
    PackageCardLine,
    PackageFeatureDefinition,
    PackageRow,
} from '@/types';

/** A charge row while it is being edited: the Taka the administrator typed. */
type EditableCharge = {
    charge_type: string;
    amount: string;
    frequency: string;
};

/** Settings that are a number of months, where no cap reads "Never ends". */
const MONTHS = ['domain_validity_months', 'hosting_validity_months'];

/** What Banij's people do for the account, in a section of their own. */
const SERVICES = [
    'content_library',
    'premium_support',
    'one_to_one_support',
    'dedicated_consultant',
    'ad_budget_usd',
];

/** Limits that are always a figure, with no Unlimited switch. */
const FIGURE_ONLY = ['ad_budget_usd'];

/** Shown only once the package includes a website. */
const WEBSITE_ONLY = [
    'website_limit',
    'domain_included',
    'domain_validity_months',
    'hosting_included',
    'hosting_validity_months',
];

/**
 * Create or change one package (§8.1, D136), in the same side panel every
 * coupon form uses, with the card beside it as partners will see it.
 *
 * Prices are typed in Taka and sent exactly as typed; the server is the only
 * place that reads them as money (D26, §36.1). The preview shows the figure as
 * typed and works nothing out.
 *
 * A limit is a number, 0 for none, or Unlimited said with its own switch: a
 * blank box used to read as unlimited and save as none.
 */
export default function PackageForm({
    row,
    packages,
    features,
    chargeTypes,
    frequencies,
    open,
    onClose,
}: {
    /** The package being changed; none makes a new one. */
    row: PackageRow | null;
    /** The other packages, for "Includes everything in". */
    packages: { slug: string; name: string }[];
    features: PackageFeatureDefinition[];
    chargeTypes: string[];
    frequencies: string[];
    open: boolean;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();

    const form = useForm({
        name: row?.name ?? '',
        slug: row?.id ?? '',
        short_description: row?.short_description ?? '',
        short_description_bn: row?.short_description_bn ?? '',
        description: row?.description ?? '',
        badge: row?.badge ?? '',
        badge_bn: row?.badge_bn ?? '',
        builds_on: row?.builds_on ?? '',
        card_lines: (row?.card_lines ?? []).map((line) => ({
            en: line.en,
            bn: line.bn ?? '',
        })) as { en: string; bn: string }[],
        fee: row?.fee.amount ?? '',
        registration_fee: row?.registration_fee?.amount ?? '',
        minimum_price: row?.minimum_price?.amount ?? '',
        lifetime: row ? row.validity_days === null : true,
        validity_days: row?.validity_days?.toString() ?? '',
        grace_period_days: row?.grace_period_days?.toString() ?? '',
        renewal_fee: row?.renewal_fee?.amount ?? '',
        renewal_frequency: row?.renewal_frequency ?? '',
        required_deposit: row?.required_deposit.amount ?? '0',
        minimum_balance: row?.minimum_balance.amount ?? '0',
        currency_code: row?.currency_code ?? 'BDT',
        is_active: row?.is_active ?? true,
        is_public: row?.is_public ?? true,
        available_from: row?.available_from?.slice(0, 10) ?? '',
        available_until: row?.available_until?.slice(0, 10) ?? '',
        features: Object.fromEntries(
            features.map((feature) => [
                feature.key,
                editorValue(feature, row?.features[feature.key], row === null),
            ]),
        ) as EditorFeatures,
        charges: (row?.charges ?? []).map((charge) => ({
            charge_type: charge.charge_type,
            amount: charge.amount.amount,
            frequency: charge.frequency,
        })) as EditableCharge[],
    });
    const { data, setData, errors, processing } = form;
    const fieldErrors = errors as Record<string, string | undefined>;

    const setFeature = (key: string, value: string) =>
        setData('features', { ...data.features, [key]: value });
    const setLines = (lines: { en: string; bn: string }[]) =>
        setData('card_lines', lines);

    // The lines read staff seats, as the package stores them.
    const seatFeatures = {
        ...data.features,
        staff_limit: staffSeats(data.features.staff_limit),
    };
    const writtenLines = data.card_lines.filter(
        (line) => line.en.trim() !== '',
    );
    const preview = {
        badge:
            (locale === 'bn' ? data.badge_bn || data.badge : data.badge) ||
            null,
        short_description:
            (locale === 'bn'
                ? data.short_description_bn || data.short_description
                : data.short_description) || null,
        builds_on:
            packages.find((one) => one.slug === data.builds_on)?.name ?? null,
        lines:
            writtenLines.length > 0
                ? writtenLines.map((line) =>
                      locale === 'bn' && line.bn.trim() !== ''
                          ? line.bn
                          : line.en,
                  )
                : automaticCardLines(seatFeatures, t),
        is_lifetime: data.lifetime,
        validity_days: data.validity_days ? Number(data.validity_days) : null,
    };

    const submit = () => {
        form.transform((current) => {
            const { lifetime, ...rest } = current;

            return {
                ...rest,
                // A lifetime package has no term, so nothing renews.
                validity_days: lifetime ? '' : current.validity_days,
                grace_period_days: lifetime ? '0' : current.grace_period_days,
                renewal_fee: lifetime ? '' : current.renewal_fee,
                renewal_frequency: lifetime ? '' : current.renewal_frequency,
                // The editor counts logins with the owner's; the package
                // stores staff seats, which leave the owner out.
                features: {
                    ...current.features,
                    staff_limit: staffSeats(current.features.staff_limit),
                },
                card_lines: current.card_lines
                    .filter((line) => line.en.trim() !== '')
                    .map((line): PackageCardLine => ({
                        en: line.en,
                        bn: line.bn.trim() === '' ? null : line.bn,
                    })),
            };
        });

        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        };

        if (row) {
            form.patch(PackageController.update.url(row.id), options);
        } else {
            form.post(PackageController.store.url(), options);
        }
    };

    const featureOf = (key: string) =>
        features.find((feature) => feature.key === key);
    const hasWebsite = data.features.dedicated_website === '1';
    const sells = data.features.partner_selling_enabled === '1';

    return (
        <CouponFormSidebar
            open={open}
            onClose={onClose}
            editing={row !== null}
            title={t(
                row ? 'package.form.edit_title' : 'package.form.create_title',
            )}
            submitLabel={t(
                row ? 'package.actions.save' : 'package.form.create',
            )}
            description={row?.name ?? t('package.form.panel_description')}
            dirty={form.isDirty}
            processing={processing}
            errors={fieldErrors}
            onSubmit={submit}
            data-test="package-drawer"
            aside={
                <div className="space-y-3" data-test="package-preview">
                    <div>
                        <p className="text-sm font-semibold">
                            {t('package.form.preview')}
                        </p>
                        <p className="text-muted-foreground text-sm">
                            {t('package.form.preview_help')}
                        </p>
                    </div>
                    <PackageCard
                        name={data.name || t('package.form.preview_name')}
                        face={preview}
                        price={<span>৳{groupDigits(data.fee || '0')}</span>}
                        action={
                            <Button
                                type="button"
                                tabIndex={-1}
                                aria-hidden="true"
                                className="pointer-events-none w-full"
                                variant={preview.badge ? 'default' : 'outline'}
                                data-tall=""
                            >
                                {t('package.choose.choose_this', {
                                    name:
                                        data.name ||
                                        t('package.form.preview_name'),
                                })}
                            </Button>
                        }
                    />
                </div>
            }
        >
            <CouponFormSection title={t('package.form.section_card')}>
                <CouponTextField
                    label={t('package.form.name')}
                    error={errors.name}
                    required
                    value={data.name}
                    onValue={(value) => {
                        setData((current) => ({
                            ...current,
                            name: value,
                            // A new package's link name follows its name
                            // until someone types one of their own.
                            slug:
                                row === null &&
                                current.slug === slugOf(current.name)
                                    ? slugOf(value)
                                    : current.slug,
                        }));
                    }}
                    maxLength={120}
                    autoComplete="off"
                    autoFocus={row === null}
                />
                <CouponTextField
                    label={t('package.form.slug')}
                    error={errors.slug}
                    required
                    value={data.slug}
                    onValue={(value) => setData('slug', value.toLowerCase())}
                    maxLength={120}
                    autoComplete="off"
                    className="font-mono"
                />
                <CouponTextField
                    label={t('package.form.short_description_en')}
                    error={errors.short_description}
                    value={data.short_description}
                    onValue={(value) => setData('short_description', value)}
                    maxLength={255}
                />
                <CouponTextField
                    label={t('package.form.short_description_bn')}
                    error={errors.short_description_bn}
                    value={data.short_description_bn}
                    onValue={(value) => setData('short_description_bn', value)}
                    maxLength={255}
                    lang="bn"
                />
                <CouponTextField
                    label={t('package.form.badge')}
                    error={errors.badge}
                    value={data.badge}
                    onValue={(value) => setData('badge', value)}
                    maxLength={40}
                />
                <CouponTextField
                    label={t('package.form.badge_bn')}
                    error={errors.badge_bn}
                    value={data.badge_bn}
                    onValue={(value) => setData('badge_bn', value)}
                    maxLength={40}
                    lang="bn"
                />
                <div className="flex flex-wrap items-center gap-2 @min-[30rem]:col-span-2">
                    <p className="text-muted-foreground flex-1 text-sm">
                        {t('package.form.badge_help')}
                    </p>
                    {data.badge === '' && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                setData((current) => ({
                                    ...current,
                                    badge: t('package.form.badge_suggestion'),
                                    badge_bn: t(
                                        'package.form.badge_suggestion_bn',
                                    ),
                                }))
                            }
                        >
                            <Sparkles className="size-4" />
                            {t('package.form.use_suggestion')}
                        </Button>
                    )}
                </div>

                <FormField
                    label={t('package.form.builds_on')}
                    description={t('package.form.builds_on_help')}
                    error={errors.builds_on}
                    className="@min-[30rem]:col-span-2"
                >
                    {(props) => (
                        <NativeSelect
                            {...props}
                            value={data.builds_on}
                            onChange={(event) =>
                                setData('builds_on', event.target.value)
                            }
                        >
                            <option value="">
                                {t('package.form.builds_on_none')}
                            </option>
                            {packages
                                .filter((one) => one.slug !== row?.id)
                                .map((one) => (
                                    <option key={one.slug} value={one.slug}>
                                        {one.name}
                                    </option>
                                ))}
                        </NativeSelect>
                    )}
                </FormField>

                <CardLines
                    lines={data.card_lines}
                    onChange={setLines}
                    errors={fieldErrors}
                    onFill={() =>
                        setLines(
                            automaticCardLines(seatFeatures, t).map((line) => ({
                                en: line,
                                bn: '',
                            })),
                        )
                    }
                />

                <FormField
                    label={t('package.form.terms')}
                    description={t('package.form.terms_help')}
                    error={errors.description}
                    className="@min-[30rem]:col-span-2"
                >
                    {(props) => (
                        <Textarea
                            {...props}
                            rows={3}
                            value={data.description}
                            onChange={(event) =>
                                setData('description', event.target.value)
                            }
                        />
                    )}
                </FormField>
            </CouponFormSection>

            <CouponFormSection title={t('package.form.section_price')}>
                <CouponTextField
                    label={t('package.form.fee')}
                    error={errors.fee}
                    required
                    unit="৳"
                    inputMode="decimal"
                    value={data.fee}
                    onValue={(value) => setData('fee', value)}
                    placeholder="0.00"
                />
                <CouponTextField
                    label={t('package.form.registration_fee')}
                    error={errors.registration_fee}
                    unit="৳"
                    inputMode="decimal"
                    value={data.registration_fee}
                    onValue={(value) => setData('registration_fee', value)}
                    placeholder={t('package.form.registration_fee_help')}
                />
                <CouponTextField
                    label={t('package.form.minimum_price')}
                    error={errors.minimum_price}
                    unit="৳"
                    inputMode="decimal"
                    value={data.minimum_price}
                    onValue={(value) => setData('minimum_price', value)}
                    placeholder="0.00"
                    fieldClassName="@min-[30rem]:col-span-2"
                />
                <p className="text-muted-foreground -mt-2 text-sm @min-[30rem]:col-span-2">
                    {t('package.form.minimum_price_help')}
                </p>
            </CouponFormSection>

            <CouponFormSection title={t('package.form.section_length')}>
                <div className="@min-[30rem]:col-span-2">
                    <CouponSwitchRow
                        label={t('package.form.lifetime')}
                        checked={data.lifetime}
                        onChange={(checked) => setData('lifetime', checked)}
                        data-test="package-lifetime"
                    />
                    <p className="text-muted-foreground mt-1.5 text-sm">
                        {t('package.form.lifetime_help')}
                    </p>
                </div>
                {!data.lifetime && (
                    <>
                        <CouponTextField
                            label={t('package.form.validity_days')}
                            error={errors.validity_days}
                            type="number"
                            min={1}
                            value={data.validity_days}
                            onValue={(value) => setData('validity_days', value)}
                        />
                        <CouponTextField
                            label={t('package.form.grace_period_days')}
                            error={errors.grace_period_days}
                            type="number"
                            min={0}
                            value={data.grace_period_days}
                            onValue={(value) =>
                                setData('grace_period_days', value)
                            }
                        />
                        <CouponTextField
                            label={t('package.form.renewal_fee')}
                            error={errors.renewal_fee}
                            unit="৳"
                            inputMode="decimal"
                            value={data.renewal_fee}
                            onValue={(value) => setData('renewal_fee', value)}
                            placeholder="0.00"
                        />
                        <FormField
                            label={t('package.form.renewal_frequency')}
                            error={errors.renewal_frequency}
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    value={data.renewal_frequency}
                                    onChange={(event) =>
                                        setData(
                                            'renewal_frequency',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="" />
                                    {frequencies.map((value) => (
                                        <option key={value} value={value}>
                                            {t(`package.frequency.${value}`)}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                    </>
                )}
            </CouponFormSection>

            <section className="min-w-0">
                <div className="mb-4">
                    <h3 className="text-foreground text-base font-semibold">
                        {t('package.form.section_includes')}
                    </h3>
                    <p className="text-muted-foreground text-sm">
                        {t('package.form.section_includes_help')}
                    </p>
                </div>
                <div className="grid grid-cols-1 items-start gap-4 @min-[30rem]:grid-cols-2">
                    {features.map((feature) => {
                        if (SERVICES.includes(feature.key)) {
                            return null;
                        }

                        if (WEBSITE_ONLY.includes(feature.key) && !hasWebsite) {
                            return null;
                        }

                        if (feature.key === 'product_publish_limit' && !sells) {
                            return null;
                        }

                        // A month count only matters once that part is free.
                        if (
                            (feature.key === 'domain_validity_months' &&
                                data.features.domain_included !== '1') ||
                            (feature.key === 'hosting_validity_months' &&
                                data.features.hosting_included !== '1')
                        ) {
                            return null;
                        }

                        return (
                            <FeatureControl
                                key={feature.key}
                                feature={featureOf(feature.key) ?? feature}
                                value={data.features[feature.key] ?? ''}
                                onChange={(value) =>
                                    setFeature(feature.key, value)
                                }
                                error={fieldErrors[`features.${feature.key}`]}
                            />
                        );
                    })}
                </div>
            </section>

            <section className="min-w-0" data-test="package-services">
                <div className="mb-4">
                    <h3 className="text-foreground text-base font-semibold">
                        {t('package.form.section_services')}
                    </h3>
                    <p className="text-muted-foreground text-sm">
                        {t('package.form.section_services_help')}
                    </p>
                </div>
                <div className="grid grid-cols-1 items-start gap-4 @min-[30rem]:grid-cols-2">
                    {features
                        .filter((feature) => SERVICES.includes(feature.key))
                        .map((feature) => (
                            <FeatureControl
                                key={feature.key}
                                feature={feature}
                                value={data.features[feature.key] ?? ''}
                                onChange={(value) =>
                                    setFeature(feature.key, value)
                                }
                                error={fieldErrors[`features.${feature.key}`]}
                            />
                        ))}
                </div>
            </section>

            <CouponFormSection title={t('package.form.wallet')}>
                <CouponTextField
                    label={t('package.form.required_deposit')}
                    error={errors.required_deposit}
                    unit="৳"
                    inputMode="decimal"
                    value={data.required_deposit}
                    onValue={(value) => setData('required_deposit', value)}
                />
                <CouponTextField
                    label={t('package.form.minimum_balance')}
                    error={errors.minimum_balance}
                    unit="৳"
                    inputMode="decimal"
                    value={data.minimum_balance}
                    onValue={(value) => setData('minimum_balance', value)}
                />
            </CouponFormSection>

            <CouponFormSection title={t('package.form.charges')} optional>
                <div className="@min-[30rem]:col-span-2">
                    <p className="text-muted-foreground mb-3 text-sm">
                        {t('package.form.charges_help')}
                    </p>
                    <ChargeEditor
                        charges={data.charges}
                        onChange={(charges) => setData('charges', charges)}
                        chargeTypes={chargeTypes}
                        frequencies={frequencies}
                    />
                </div>
            </CouponFormSection>

            <CouponFormSection title={t('package.form.availability')}>
                <CouponSwitchRow
                    label={t('package.form.is_active')}
                    checked={data.is_active}
                    onChange={(checked) => setData('is_active', checked)}
                />
                <CouponSwitchRow
                    label={t('package.form.is_public')}
                    checked={data.is_public}
                    onChange={(checked) => setData('is_public', checked)}
                />
                <FormField
                    label={t('package.form.available_from')}
                    error={errors.available_from}
                >
                    {(props) => (
                        <DateField
                            id={props.id}
                            value={data.available_from}
                            onChange={(value) =>
                                setData('available_from', value)
                            }
                        />
                    )}
                </FormField>
                <FormField
                    label={t('package.form.available_until')}
                    error={errors.available_until}
                >
                    {(props) => (
                        <DateField
                            id={props.id}
                            end
                            value={data.available_until}
                            onChange={(value) =>
                                setData('available_until', value)
                            }
                        />
                    )}
                </FormField>
            </CouponFormSection>
        </CouponFormSidebar>
    );
}

/**
 * The editor's value for a setting: '1'/'0' for yes or no, 'unlimited' for a
 * limit with no cap, else the number.
 */
function editorValue(
    feature: PackageFeatureDefinition,
    value: boolean | number | string | null | undefined,
    isNew: boolean,
): string {
    if (feature.type === 'boolean') {
        return value === true || value === '1' ? '1' : '0';
    }

    if (feature.type === 'limit') {
        if (value === null && !isNew) {
            return 'unlimited';
        }

        if (value === undefined || value === null) {
            return feature.key === 'staff_limit' ? '1' : '';
        }

        // Staff seats leave the owner out; the editor counts logins.
        return feature.key === 'staff_limit'
            ? String(Number(value) + 1)
            : String(value);
    }

    return value === null || value === undefined ? '' : String(value);
}

/**
 * A typed Taka figure with its thousands marked, for the preview only: the
 * digits as typed, grouped, nothing parsed or worked out (§36.1).
 */
function groupDigits(typed: string): string {
    const [whole, fraction] = typed.split('.');

    return (
        whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') +
        (fraction === undefined ? '' : `.${fraction}`)
    );
}

/** Logins as the editor counts them, the owner's included, back to staff seats. */
function staffSeats(logins: string): string {
    if (logins === 'unlimited' || logins.trim() === '') {
        return logins;
    }

    return String(Math.max(0, Number(logins) - 1));
}

function slugOf(name: string): string {
    return name
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

/** One setting: a switch for yes or no, a number with an Unlimited switch for a limit. */
function FeatureControl({
    feature,
    value,
    onChange,
    error,
}: {
    feature: PackageFeatureDefinition;
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    const { t } = useTranslation();
    const label = t(`package.form.feature.${feature.key}`);
    const helpKey = `package.form.feature_help.${feature.key}`;
    const help = t(helpKey);
    const description = help === helpKey ? undefined : help;

    if (feature.type === 'boolean') {
        return (
            <div
                className={cn('min-w-0', !description && 'self-end')}
                data-test={`feature-${feature.key}`}
            >
                <CouponSwitchRow
                    label={label}
                    checked={value === '1'}
                    onChange={(checked) => onChange(checked ? '1' : '0')}
                />
                {description && (
                    <p className="text-muted-foreground mt-1.5 text-sm">
                        {description}
                    </p>
                )}
            </div>
        );
    }

    const unlimited = value === 'unlimited';
    const figureOnly = FIGURE_ONLY.includes(feature.key);
    const noCap = MONTHS.includes(feature.key)
        ? t('package.form.no_end')
        : t('package.form.unlimited');

    return (
        <FormField
            label={label}
            description={description}
            error={error}
            className="min-w-0"
        >
            {(props) => (
                <div
                    className="flex items-center gap-2"
                    data-test={`feature-${feature.key}`}
                >
                    <Input
                        {...props}
                        type="number"
                        min={feature.key === 'staff_limit' ? 1 : 0}
                        inputMode="numeric"
                        value={unlimited ? '' : value}
                        placeholder={unlimited ? noCap : '0'}
                        disabled={unlimited}
                        onChange={(event) => onChange(event.target.value)}
                        className="min-w-0 flex-1"
                    />
                    {!figureOnly && (
                        <label className="flex h-9 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm">
                            <ToggleSwitch
                                checked={unlimited}
                                label={noCap}
                                onCheckedChange={(checked) =>
                                    onChange(checked ? 'unlimited' : '')
                                }
                            />
                            <span>{noCap}</span>
                        </label>
                    )}
                </div>
            )}
        </FormField>
    );
}

/** The card's own lines, each in English and Bangla, in order. */
function CardLines({
    lines,
    onChange,
    onFill,
    errors,
}: {
    lines: { en: string; bn: string }[];
    onChange: (lines: { en: string; bn: string }[]) => void;
    onFill: () => void;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTranslation();
    const update = (
        index: number,
        patch: Partial<{ en: string; bn: string }>,
    ) =>
        onChange(
            lines.map((line, i) =>
                i === index ? { ...line, ...patch } : line,
            ),
        );
    const move = (index: number, by: number) => {
        const next = [...lines];
        const [line] = next.splice(index, 1);
        next.splice(index + by, 0, line);
        onChange(next);
    };

    return (
        <div
            className="space-y-3 @min-[30rem]:col-span-2"
            data-test="card-lines"
        >
            <div>
                <p className="text-sm font-medium">{t('package.form.lines')}</p>
                <p className="text-muted-foreground text-sm">
                    {t('package.form.lines_help')}
                </p>
            </div>

            {lines.length > 0 && (
                <ol className="space-y-2">
                    {lines.map((line, index) => (
                        <li
                            key={index}
                            className="bg-surface-subtle grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 rounded-lg border p-2"
                        >
                            <div className="grid min-w-0 gap-2">
                                <Input
                                    aria-label={t('package.form.line_en', {
                                        number: index + 1,
                                    })}
                                    aria-invalid={
                                        errors[`card_lines.${index}.en`]
                                            ? true
                                            : undefined
                                    }
                                    value={line.en}
                                    maxLength={160}
                                    placeholder={t('package.form.line_en', {
                                        number: index + 1,
                                    })}
                                    onChange={(event) =>
                                        update(index, {
                                            en: event.target.value,
                                        })
                                    }
                                />
                                <Input
                                    lang="bn"
                                    aria-label={t('package.form.line_bn', {
                                        number: index + 1,
                                    })}
                                    value={line.bn}
                                    maxLength={160}
                                    placeholder={t('package.form.line_bn', {
                                        number: index + 1,
                                    })}
                                    onChange={(event) =>
                                        update(index, {
                                            bn: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <div className="flex flex-col items-center gap-0.5 @min-[30rem]:flex-row">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-9"
                                    disabled={index === 0}
                                    onClick={() => move(index, -1)}
                                    aria-label={t('package.form.move_up')}
                                >
                                    <ArrowUp className="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-9"
                                    disabled={index === lines.length - 1}
                                    onClick={() => move(index, 1)}
                                    aria-label={t('package.form.move_down')}
                                >
                                    <ArrowDown className="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-9"
                                    onClick={() =>
                                        onChange(
                                            lines.filter((_, i) => i !== index),
                                        )
                                    }
                                    aria-label={t('package.form.remove_line')}
                                >
                                    <X className="size-4" />
                                </Button>
                            </div>
                        </li>
                    ))}
                </ol>
            )}

            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={lines.length >= 12}
                    onClick={() => onChange([...lines, { en: '', bn: '' }])}
                >
                    <Plus className="size-4" />
                    {t('package.form.add_line')}
                </Button>
                {lines.length === 0 && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={onFill}
                    >
                        {t('package.form.fill_lines')}
                    </Button>
                )}
            </div>
        </div>
    );
}

/** Extra charges: setup, maintenance, domain and hosting, each with how often. */
function ChargeEditor({
    charges,
    onChange,
    chargeTypes,
    frequencies,
}: {
    charges: EditableCharge[];
    onChange: (charges: EditableCharge[]) => void;
    chargeTypes: string[];
    frequencies: string[];
}) {
    const { t } = useTranslation();

    const update = (index: number, patch: Partial<EditableCharge>) =>
        onChange(
            charges.map((charge, i) =>
                i === index ? { ...charge, ...patch } : charge,
            ),
        );

    return (
        <div className="space-y-2">
            {charges.map((charge, index) => (
                <div
                    key={index}
                    className="bg-surface-subtle grid items-center gap-2 rounded-lg border p-2 @min-[30rem]:grid-cols-[1fr_1fr_1fr_auto]"
                >
                    <NativeSelect
                        aria-label={t('package.form.charge_type')}
                        value={charge.charge_type}
                        onChange={(event) =>
                            update(index, { charge_type: event.target.value })
                        }
                    >
                        {chargeTypes.map((value) => (
                            <option key={value} value={value}>
                                {t(`package.charge_type.${value}`)}
                            </option>
                        ))}
                    </NativeSelect>
                    <div className="relative">
                        <span
                            aria-hidden="true"
                            className="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm"
                        >
                            ৳
                        </span>
                        <Input
                            aria-label={t('package.form.charge_amount')}
                            inputMode="decimal"
                            placeholder="0.00"
                            className="pl-7"
                            value={charge.amount}
                            onChange={(event) =>
                                update(index, { amount: event.target.value })
                            }
                        />
                    </div>
                    <NativeSelect
                        aria-label={t('package.form.charge_frequency')}
                        value={charge.frequency}
                        onChange={(event) =>
                            update(index, { frequency: event.target.value })
                        }
                    >
                        {frequencies.map((value) => (
                            <option key={value} value={value}>
                                {t(`package.frequency.${value}`)}
                            </option>
                        ))}
                    </NativeSelect>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-9 justify-self-end"
                        onClick={() =>
                            onChange(charges.filter((_, i) => i !== index))
                        }
                        aria-label={t('package.form.remove_charge')}
                    >
                        <X className="size-4" />
                    </Button>
                </div>
            ))}

            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() =>
                    onChange([
                        ...charges,
                        {
                            charge_type: chargeTypes[0] ?? 'website_setup',
                            amount: '0',
                            frequency: 'once',
                        },
                    ])
                }
            >
                <Plus className="size-4" />
                {t('package.form.add_charge')}
            </Button>
        </div>
    );
}
