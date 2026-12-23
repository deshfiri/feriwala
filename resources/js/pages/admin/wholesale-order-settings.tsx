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
import { Label } from '@/components/ui/label';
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
            className="space-y-5"
        >
            {({ errors, processing }) => (
                <>
                    {flag('enabled', enabled)}
                    {flag('per_product_enabled', perProduct)}
                    {flag('order_amount_enabled', amount)}
                    {flag('order_quantity_enabled', quantity)}

                    <div className="flex items-center justify-between gap-4">
                        <Label>{t('wholesale.settings.enabled')}</Label>
                        <ToggleSwitch
                            checked={enabled}
                            onCheckedChange={setEnabled}
                            label={t('wholesale.settings.enabled')}
                        />
                    </div>

                    {/* Greyed while the rules are off, but still sent: switching
                        them off keeps the values for when they are back on. */}
                    <div
                        className={cn(
                            'space-y-4 transition-opacity',
                            !enabled && 'opacity-60',
                        )}
                    >
                        <RuleRow
                            id="per-product"
                            label={t('wholesale.settings.per_product')}
                            on={perProduct}
                            onToggle={setPerProduct}
                            error={errors.per_product}
                        >
                            <Input
                                id="per-product"
                                name="per_product"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                step={1}
                                required
                                defaultValue={settings.per_product}
                                readOnly={!perProduct}
                                className={cn(
                                    'w-28 text-right tabular-nums',
                                    !perProduct && 'opacity-60',
                                )}
                            />
                        </RuleRow>

                        <RuleRow
                            id="order-amount"
                            label={t('wholesale.settings.order_amount')}
                            on={amount}
                            onToggle={setAmount}
                            error={errors.order_amount}
                        >
                            {/* The amount as typed, exactly: the server reads it as Taka. */}
                            <div className="relative w-36">
                                <span className="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm">
                                    ৳
                                </span>
                                <Input
                                    id="order-amount"
                                    name="order_amount"
                                    inputMode="decimal"
                                    required
                                    defaultValue={settings.order_amount.amount}
                                    readOnly={!amount}
                                    className={cn(
                                        'pl-7 text-right tabular-nums',
                                        !amount && 'opacity-60',
                                    )}
                                />
                            </div>
                        </RuleRow>

                        <RuleRow
                            id="order-quantity"
                            label={t('wholesale.settings.order_quantity')}
                            on={quantity}
                            onToggle={setQuantity}
                            error={errors.order_quantity}
                        >
                            <Input
                                id="order-quantity"
                                name="order_quantity"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                step={1}
                                required
                                defaultValue={settings.order_quantity}
                                readOnly={!quantity}
                                className={cn(
                                    'w-28 text-right tabular-nums',
                                    !quantity && 'opacity-60',
                                )}
                            />
                        </RuleRow>

                        <div className="grid gap-2">
                            <Label>{t('wholesale.settings.logic')}</Label>
                            <div className="grid grid-cols-2 gap-2">
                                {(['or', 'and'] as const).map((logic) => (
                                    <label
                                        key={logic}
                                        className="border-border has-checked:border-brand has-checked:bg-brand-subtle flex h-9 cursor-pointer items-center gap-2 rounded-lg border px-3 text-sm font-medium transition-colors"
                                    >
                                        <input
                                            type="radio"
                                            name="logic"
                                            value={logic}
                                            defaultChecked={
                                                settings.logic === logic
                                            }
                                            className="accent-brand size-4"
                                        />
                                        {t(`wholesale.settings.logic_${logic}`)}
                                    </label>
                                ))}
                            </div>
                            <InputError message={errors.logic} />
                        </div>
                    </div>

                    <SubmitButton processing={processing}>
                        {t('wholesale.settings.save')}
                    </SubmitButton>
                </>
            )}
        </EditForm>
    );
}

/**
 * One rule: its switch and name on the left, its value on the right, the
 * value field greyed while the rule is off (still sent, so it is kept).
 */
function RuleRow({
    label,
    on,
    onToggle,
    error,
    children,
}: {
    id: string;
    label: string;
    on: boolean;
    onToggle: (on: boolean) => void;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-1">
            <div className="flex items-center justify-between gap-4">
                <div className="flex items-center gap-3">
                    <ToggleSwitch
                        checked={on}
                        onCheckedChange={onToggle}
                        label={label}
                    />
                    <span className="text-sm font-medium">{label}</span>
                </div>
                {children}
            </div>
            <InputError message={error} />
        </div>
    );
}
