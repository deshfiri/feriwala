import { useForm } from '@inertiajs/react';
import PackageDiscountController from '@/actions/App/Http/Controllers/Admin/PackageDiscountController';
import CouponFormSidebar, {
    CouponFormSection,
    CouponSwitchRow,
    CouponTextField,
} from '@/components/coupons/coupon-form-sidebar';
import ChoiceGroup from '@/components/forms/choice-group';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import { OfferBadge, RegularPrice } from '@/components/packages/package-offer';
import PartnerPicker, { type PartnerOption } from '@/components/partner-picker';
import useServerPreview from '@/hooks/use-server-preview';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { PackageDiscountRow, PackageOfferRow } from '@/types';

/** A package on the Discounts tab. */
export type DiscountedPackage = PackageOfferRow & {
    id: string;
    name: string;
    fee: Money;
};

/** A package a discount can be put on. */
export type PackageChoice = PartnerOption & {
    version: string;
    /** It has a discount now, or one set to start. */
    discounted: boolean;
};

/** What is typed for one kind of purchase, sent as typed. */
type Discount = { on: boolean; type: 'percentage' | 'fixed'; value: string };

type Kind = 'registration' | 'upgrade';

type Figures = {
    regular: Money;
    /** Null when the discount is as big as the price, and so not used. */
    price: Money | null;
    percent_off: number;
};

/** What partners would pay, worked out by the server as it is typed. */
type Preview = {
    package: string;
    registration: Figures | null;
    upgrades: (Figures & { from: string })[];
}[];

const KINDS: Kind[] = ['registration', 'upgrade'];

/**
 * A discount on one or more packages (D156): the packages, a figure for new
 * registrations and one for upgrades, and its dates, with what partners would
 * pay beside them. One that is over opens with its figures kept, so running it
 * again only needs new dates.
 */
export default function PackageDiscountForm({
    editing,
    packages,
    open,
    onClose,
}: {
    /** The package whose discount is changed; none makes a new one. */
    editing: DiscountedPackage | null;
    packages: PackageChoice[];
    open: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const live = editing?.is_live === true;
    const running = editing?.status === 'active';
    const later = editing?.status === 'scheduled';

    const form = useForm({
        packages: editing ? [editing.id] : ([] as string[]),
        registration: typed(editing?.registration ?? null, editing === null),
        upgrade: typed(editing?.upgrade ?? null, false),
        // `now` also keeps the start of a discount already running.
        starts: later ? 'scheduled' : 'now',
        starts_at: later ? (editing?.starts_at ?? '') : '',
        duration: live && editing?.ends_at ? 'limited' : 'open',
        ends_at: live ? (editing?.ends_at ?? '') : '',
    });
    const { data, setData, processing } = form;
    const errors = form.errors as Partial<Record<string, string>>;

    const wanted = (kind: Kind) =>
        data[kind].on && data[kind].value.trim() !== ''
            ? { type: data[kind].type, value: data[kind].value.trim() }
            : null;
    const registration = wanted('registration');
    const upgrade = wanted('upgrade');
    const { preview } = useServerPreview<Preview>(
        PackageDiscountController.preview.url(),
        data.packages.length === 0 ||
            (registration === null && upgrade === null)
            ? null
            : { packages: data.packages, registration, upgrade },
    );

    const replaced = packages.filter(
        (one) =>
            one.discounted &&
            one.value !== editing?.id &&
            data.packages.includes(one.value),
    );

    const submit = () => {
        form.transform((now) => ({
            ...now,
            versions: Object.fromEntries(
                packages
                    .filter((one) => now.packages.includes(one.value))
                    .map((one) => [one.value, one.version]),
            ),
        }));
        form.post(PackageDiscountController.store.url(), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <CouponFormSidebar
            open={open}
            onClose={onClose}
            editing={editing !== null}
            title={t(editing ? 'package.offer.edit' : 'package.offer.add')}
            description={editing?.name}
            submitLabel={t('package.offer.save')}
            dirty={form.isDirty}
            processing={processing}
            errors={errors}
            onSubmit={submit}
            aside={<PartnersPay preview={preview} />}
        >
            <CouponFormSection title={t('package.offer.discount')}>
                <FormField
                    label={t('package.offer.packages')}
                    error={errors.packages ?? errors.versions}
                    required
                    className="min-w-0 @min-[30rem]:col-span-2"
                >
                    {(props) => (
                        <PartnerPicker
                            id={props.id}
                            partners={packages}
                            value={data.packages}
                            onChange={(value) => setData('packages', value)}
                            placeholder={t('package.offer.choose_packages')}
                        />
                    )}
                </FormField>
                {replaced.length > 0 && (
                    <p
                        className="text-muted-foreground -mt-2 text-sm @min-[30rem]:col-span-2"
                        data-test="discount-replaces"
                    >
                        {t('package.offer.replaces', {
                            packages: replaced
                                .map((one) => one.label)
                                .join(', '),
                        })}
                    </p>
                )}
                {KINDS.map((kind) => (
                    <DiscountFields
                        key={kind}
                        kind={kind}
                        value={data[kind]}
                        errors={errors}
                        onChange={(change) =>
                            setData(kind, { ...data[kind], ...change })
                        }
                    />
                ))}
            </CouponFormSection>

            <CouponFormSection title={t('package.offer.dates')}>
                <ChoiceGroup
                    name="offer_starts"
                    label={t('package.offer.starts')}
                    className="@min-[30rem]:col-span-2"
                    value={data.starts}
                    onChange={(starts) => setData('starts', starts)}
                    choices={[
                        running
                            ? {
                                  value: 'now',
                                  label: t('package.offer.running'),
                                  hint: t('package.offer.since', {
                                      date: editing?.starts_label ?? '',
                                  }),
                              }
                            : { value: 'now', label: t('package.offer.now') },
                        {
                            value: 'scheduled',
                            label: t('package.offer.scheduled'),
                        },
                    ]}
                />
                {data.starts === 'scheduled' && (
                    <FormField
                        label={t('package.offer.starts_at')}
                        error={errors.starts_at}
                        required
                        className="@min-[30rem]:col-span-2"
                    >
                        {(props) => (
                            <DateField
                                id={props.id}
                                time
                                value={data.starts_at}
                                onChange={(value) =>
                                    setData('starts_at', value)
                                }
                                data-test="offer-starts-at"
                            />
                        )}
                    </FormField>
                )}
                <ChoiceGroup
                    name="offer_duration"
                    label={t('package.offer.duration')}
                    className="@min-[30rem]:col-span-2"
                    value={data.duration}
                    onChange={(duration) => setData('duration', duration)}
                    choices={[
                        { value: 'open', label: t('package.offer.open') },
                        { value: 'limited', label: t('package.offer.limited') },
                    ]}
                />
                {data.duration === 'limited' && (
                    <FormField
                        label={t('package.offer.ends_at')}
                        error={errors.ends_at}
                        required
                        className="@min-[30rem]:col-span-2"
                    >
                        {(props) => (
                            <DateField
                                id={props.id}
                                time
                                end
                                value={data.ends_at}
                                onChange={(value) => setData('ends_at', value)}
                                data-test="offer-ends-at"
                            />
                        )}
                    </FormField>
                )}
            </CouponFormSection>
        </CouponFormSidebar>
    );
}

/** One kind of purchase: whether it is for it, and how much comes off. */
function DiscountFields({
    kind,
    value,
    errors,
    onChange,
}: {
    kind: Kind;
    value: Discount;
    errors: Partial<Record<string, string>>;
    onChange: (change: Partial<Discount>) => void;
}) {
    const { t } = useTranslation();
    const percent = value.type === 'percentage';

    return (
        <>
            <CouponSwitchRow
                label={t(`package.offer.for.${kind}`)}
                checked={value.on}
                onChange={(on) => onChange({ on })}
                className="@min-[30rem]:col-span-2"
                data-test={`discount-${kind}`}
            />
            {errors[`${kind}.on`] && (
                <p
                    className="text-danger -mt-2 text-sm @min-[30rem]:col-span-2"
                    role="alert"
                >
                    {errors[`${kind}.on`]}
                </p>
            )}
            {value.on && (
                <>
                    <FormField
                        label={t('package.offer.type')}
                        error={errors[`${kind}.type`]}
                    >
                        {(props) => (
                            <NativeSelect
                                {...props}
                                value={value.type}
                                onChange={(event) =>
                                    onChange({
                                        type: event.target
                                            .value as Discount['type'],
                                    })
                                }
                                data-test={`discount-${kind}-type`}
                            >
                                {(['percentage', 'fixed'] as const).map(
                                    (type) => (
                                        <option key={type} value={type}>
                                            {t(`package.offer.types.${type}`)}
                                        </option>
                                    ),
                                )}
                            </NativeSelect>
                        )}
                    </FormField>
                    <CouponTextField
                        label={t(`package.offer.types.${value.type}`)}
                        error={errors[`${kind}.value`]}
                        required
                        unit={percent ? '%' : '৳'}
                        inputMode="decimal"
                        value={value.value}
                        onValue={(next) => onChange({ value: next })}
                        placeholder={percent ? '50' : '0.00'}
                        data-test={`discount-${kind}-value`}
                    />
                    {kind === 'upgrade' && (
                        <p className="text-muted-foreground -mt-2 text-sm @min-[30rem]:col-span-2">
                            {t('package.offer.upgrade_help')}
                        </p>
                    )}
                </>
            )}
        </>
    );
}

/** What partners would pay for each package chosen, as the server says. */
function PartnersPay({ preview }: { preview: Preview | null }) {
    const { t } = useTranslation();

    return (
        <section aria-live="polite" data-test="partners-pay">
            <h3 className="text-foreground mb-2 text-base font-semibold">
                {t('package.offer.partners_pay')}
            </h3>
            {preview === null || preview.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('package.offer.fill_in')}
                </p>
            ) : (
                <ul className="divide-border divide-y rounded-xl border">
                    {preview.map((one) => (
                        <li key={one.package} className="space-y-3 p-4">
                            <p className="font-semibold">{one.package}</p>
                            {one.registration && (
                                <Pays
                                    label={t('package.offer.new_partner')}
                                    figures={one.registration}
                                />
                            )}
                            {one.upgrades.map((upgrade) => (
                                <Pays
                                    key={upgrade.from}
                                    label={t('package.offer.upgrade_from', {
                                        package: upgrade.from,
                                    })}
                                    figures={upgrade}
                                />
                            ))}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function Pays({ label, figures }: { label: string; figures: Figures }) {
    const { t } = useTranslation();

    return (
        <div className="space-y-0.5 text-sm">
            <p className="text-muted-foreground">{label}</p>
            <p className="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
                <MoneyAmount
                    amount={figures.price ?? figures.regular}
                    size="inherit"
                />
                {figures.price && (
                    <>
                        <RegularPrice amount={figures.regular} />
                        <OfferBadge percent={figures.percent_off} />
                    </>
                )}
            </p>
            {figures.price === null && (
                <p className="text-warning text-xs">
                    {t('package.offer.not_used')}
                </p>
            )}
        </div>
    );
}

/** A stored figure as its boxes hold it. */
function typed(row: PackageDiscountRow | null, on: boolean): Discount {
    return {
        on: row !== null || on,
        type: row?.type ?? 'percentage',
        value: row?.value ?? '',
    };
}
