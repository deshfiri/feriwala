import { Head, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import WholesaleOrderSettingsController from '@/actions/App/Http/Controllers/Admin/WholesaleOrderSettingsController';
import ConfirmButton from '@/components/confirm/confirm-button';
import EditCard, { EditForm } from '@/components/edit-card';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import ToggleSwitch from '@/components/toggle-switch';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';

type Settings = {
    enabled: boolean;
    per_product_enabled: boolean;
    per_product: number;
    order_amount_enabled: boolean;
    order_amount: Money;
    order_quantity_enabled: boolean;
    order_quantity: number;
    logic: 'or' | 'and';
};

/**
 * Admin → Settings → Wholesale order settings (D116): the minimum order rules
 * every wholesale cart and new order is held to. Saved values read as text
 * until Edit; Save changes applies them at once to every cart and new order.
 */
export default function WholesaleOrderSettings({
    settings,
    can,
}: {
    settings: Settings;
    defaults: Settings;
    can: { manage: boolean };
}) {
    const { t } = useTranslation();

    const pieces = (count: number) => t('wholesale.settings.pieces', { count });

    return (
        <>
            <Head title={t('wholesale.settings.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('wholesale.settings.title')}
                    actions={
                        can.manage ? (
                            <ConfirmButton
                                variant="outline"
                                size="sm"
                                confirm={{
                                    title: t('wholesale.settings.reset_title'),
                                    description: t(
                                        'wholesale.settings.reset_description',
                                    ),
                                    confirmLabel: t('wholesale.settings.reset'),
                                    destructive: false,
                                }}
                                onClick={() =>
                                    router.post(
                                        WholesaleOrderSettingsController.reset.url(),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {t('wholesale.settings.reset')}
                            </ConfirmButton>
                        ) : undefined
                    }
                />

                <EditCard
                    title={t('wholesale.settings.rules')}
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('wholesale.settings.enabled'),
                            value: settings.enabled,
                        },
                        {
                            label: t('wholesale.settings.per_product'),
                            value: settings.per_product_enabled
                                ? pieces(settings.per_product)
                                : false,
                        },
                        {
                            label: t('wholesale.settings.order_amount'),
                            value: settings.order_amount_enabled ? (
                                <MoneyAmount amount={settings.order_amount} />
                            ) : (
                                false
                            ),
                        },
                        {
                            label: t('wholesale.settings.order_quantity'),
                            value: settings.order_quantity_enabled
                                ? pieces(settings.order_quantity)
                                : false,
                        },
                        {
                            label: t('wholesale.settings.logic'),
                            value: t(
                                `wholesale.settings.logic_${settings.logic}`,
                            ),
                            wide: true,
                        },
                    ]}
                >
                    <RulesForm settings={settings} />
                </EditCard>
            </PageContainer>
        </>
    );
}

function RulesForm({ settings }: { settings: Settings }) {
    const { t } = useTranslation();
    const [enabled, setEnabled] = useState(settings.enabled);
    const [perProduct, setPerProduct] = useState(settings.per_product_enabled);
    const [amount, setAmount] = useState(settings.order_amount_enabled);
    const [quantity, setQuantity] = useState(settings.order_quantity_enabled);

    const flag = (name: string, on: boolean) => (
        <input type="hidden" name={name} value={on ? '1' : '0'} />
    );

    return (
        <EditForm
            {...WholesaleOrderSettingsController.update.form()}
            options={{ preserveScroll: true }}
            className="space-y-4"
        >
            {({ errors, processing }) => (
                <>
                    {flag('enabled', enabled)}
                    {flag('per_product_enabled', perProduct)}
                    {flag('order_amount_enabled', amount)}
                    {flag('order_quantity_enabled', quantity)}

                    {/* One list: the master switch, then each rule with its value. */}
                    <div className="divide-border divide-y rounded-lg border">
                        <SwitchRow
                            label={t('wholesale.settings.enabled')}
                            on={enabled}
                            onToggle={setEnabled}
                            strong
                        />

                        {/* Greyed while the rules are off, but still sent:
                            switching them off keeps the values for later. */}
                        <div
                            className={cn(
                                'divide-border divide-y transition-opacity',
                                !enabled && 'opacity-60',
                            )}
                        >
                            <SwitchRow
                                label={t('wholesale.settings.per_product')}
                                on={perProduct}
                                onToggle={setPerProduct}
                                error={errors.per_product}
                            >
                                <UnitField
                                    id="per-product"
                                    name="per_product"
                                    defaultValue={String(settings.per_product)}
                                    suffix={t('wholesale.settings.pcs')}
                                    off={!perProduct}
                                    whole
                                />
                            </SwitchRow>

                            <SwitchRow
                                label={t('wholesale.settings.order_amount')}
                                on={amount}
                                onToggle={setAmount}
                                error={errors.order_amount}
                            >
                                {/* The amount as typed, exactly: the server reads it as Taka. */}
                                <UnitField
                                    id="order-amount"
                                    name="order_amount"
                                    defaultValue={settings.order_amount.amount}
                                    prefix="৳"
                                    off={!amount}
                                />
                            </SwitchRow>

                            <SwitchRow
                                label={t('wholesale.settings.order_quantity')}
                                on={quantity}
                                onToggle={setQuantity}
                                error={errors.order_quantity}
                            >
                                <UnitField
                                    id="order-quantity"
                                    name="order_quantity"
                                    defaultValue={String(
                                        settings.order_quantity,
                                    )}
                                    suffix={t('wholesale.settings.pcs')}
                                    off={!quantity}
                                    whole
                                />
                            </SwitchRow>
                        </div>
                    </div>

                    <fieldset
                        className={cn(
                            'grid gap-2 transition-opacity',
                            !enabled && 'opacity-60',
                        )}
                    >
                        <legend className="mb-2 text-sm font-medium">
                            {t('wholesale.settings.logic')}
                        </legend>

                        <div className="grid gap-2 sm:grid-cols-2">
                            {(['or', 'and'] as const).map((logic) => (
                                <label
                                    key={logic}
                                    className="border-border has-checked:border-brand has-checked:bg-brand-subtle hover:bg-muted/50 flex cursor-pointer items-start gap-2.5 rounded-lg border px-3 py-2 transition-colors"
                                >
                                    <input
                                        type="radio"
                                        name="logic"
                                        value={logic}
                                        defaultChecked={
                                            settings.logic === logic
                                        }
                                        className="accent-brand mt-0.5 size-4 shrink-0"
                                    />
                                    <span className="grid">
                                        <span className="text-sm font-medium">
                                            {t(
                                                `wholesale.settings.logic_${logic}`,
                                            )}
                                        </span>
                                        <span className="text-muted-foreground text-xs">
                                            {t(
                                                `wholesale.settings.logic_${logic}_help`,
                                            )}
                                        </span>
                                    </span>
                                </label>
                            ))}
                        </div>

                        <InputError message={errors.logic} />
                    </fieldset>

                    <SubmitButton processing={processing}>
                        {t('wholesale.settings.save')}
                    </SubmitButton>
                </>
            )}
        </EditForm>
    );
}

/**
 * One row of the list: its switch and name on the left, its value (if any)
 * on the right, every value field the same width so they line up.
 */
function SwitchRow({
    label,
    on,
    onToggle,
    error,
    strong = false,
    children,
}: {
    label: string;
    on: boolean;
    onToggle: (on: boolean) => void;
    error?: string;
    strong?: boolean;
    children?: ReactNode;
}) {
    return (
        <div className="grid gap-1 px-4 py-1.5">
            <div className="flex min-h-8 flex-wrap items-center justify-between gap-x-4 gap-y-1.5">
                <div className="flex items-center gap-3">
                    <ToggleSwitch
                        checked={on}
                        onCheckedChange={onToggle}
                        label={label}
                    />
                    <span
                        className={cn(
                            'text-sm',
                            strong ? 'font-semibold' : 'font-medium',
                        )}
                    >
                        {label}
                    </span>
                </div>
                {/* On a phone the value drops under its name, lined up with it. */}
                {children && <div className="max-sm:ps-14">{children}</div>}
            </div>
            <InputError message={error} />
        </div>
    );
}

/**
 * A value with its unit inside the field: ৳ before an amount, PCS after a
 * count. Greyed, never disabled, while its rule is off, so it is still sent
 * and kept.
 */
function UnitField({
    id,
    name,
    defaultValue,
    prefix,
    suffix,
    off,
    whole = false,
}: {
    id: string;
    name: string;
    defaultValue: string;
    prefix?: string;
    suffix?: string;
    off: boolean;
    /** Whole pieces only. */
    whole?: boolean;
}) {
    return (
        <div className="relative w-40">
            {prefix && (
                <span className="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm">
                    {prefix}
                </span>
            )}
            <Input
                id={id}
                name={name}
                required
                inputMode={whole ? 'numeric' : 'decimal'}
                pattern={whole ? '[0-9]*' : undefined}
                defaultValue={defaultValue}
                readOnly={off}
                className={cn(
                    'h-8 text-right tabular-nums',
                    prefix && 'pl-8',
                    suffix && 'pr-12',
                    off && 'text-muted-foreground',
                )}
            />
            {suffix && (
                <span className="text-muted-foreground pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs font-medium">
                    {suffix}
                </span>
            )}
        </div>
    );
}
