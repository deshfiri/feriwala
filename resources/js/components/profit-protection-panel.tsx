import { router, useForm } from '@inertiajs/react';
import { Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SearchSelect from '@/components/forms/search-select';
import Notice from '@/components/notice';
import type { PartnerOption } from '@/components/partner-picker';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import WholesaleProfitRuleController from '@/actions/App/Http/Controllers/Admin/WholesaleProfitRuleController';

type Figures = {
    minimum_profit: Money | null;
    minimum_profit_percent: string | null;
    operational_cost: Money | null;
    coupons_allowed: boolean;
};

export type ProfitProtection = {
    configured: boolean;
    general: Figures | null;
    overrides: (Figures & {
        id: string;
        target: 'category' | 'product';
        target_id: string | null;
        label: string | null;
    })[];
};

type Editing =
    | { kind: 'general' }
    | {
          kind: 'override';
          target: 'category' | 'product';
          id: string;
          figures: Figures | null;
      };

/**
 * Wholesale profit protection (D124), on the Wholesale coupons tab: what a
 * product must still earn after a coupon and what it costs to run, for all
 * products, and a category's or a product's own. The figures are shown as
 * text; Edit opens them in a dialog.
 */
export default function ProfitProtectionPanel({
    protection,
    products,
    categories,
    canEdit,
}: {
    protection: ProfitProtection;
    products: PartnerOption[];
    categories: PartnerOption[];
    canEdit: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [editing, setEditing] = useState<Editing | null>(null);

    const figures = (one: Figures | null) => {
        const parts = [
            one?.minimum_profit && one.minimum_profit.formatted,
            one?.minimum_profit_percent && `${one.minimum_profit_percent}%`,
        ].filter((part): part is string => Boolean(part));

        return {
            profit:
                parts.length > 0
                    ? parts.join(' · ')
                    : t('billing.profit_rules.follows'),
            running:
                one?.operational_cost?.formatted ??
                t('billing.profit_rules.follows'),
        };
    };

    const remove = async (override: ProfitProtection['overrides'][number]) => {
        if (
            await confirm({
                title: t('billing.profit_rules.confirm_remove', {
                    name: override.label ?? '',
                }),
                confirmLabel: t('billing.profit_rules.remove'),
            })
        ) {
            router.delete(
                WholesaleProfitRuleController.destroy.url(override.id),
                {
                    preserveScroll: true,
                },
            );
        }
    };

    const general = figures(protection.general);

    return (
        <SectionCard
            title={t('billing.profit_rules.title')}
            description={t('billing.profit_rules.help')}
            actions={
                canEdit ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            setEditing({
                                kind: 'override',
                                target: 'category',
                                id: '',
                                figures: null,
                            })
                        }
                    >
                        <Plus aria-hidden="true" />
                        {t('billing.profit_rules.add')}
                    </Button>
                ) : undefined
            }
            contentClassName="space-y-4"
        >
            {!protection.configured && (
                <Notice
                    tone="warning"
                    title={t('billing.profit_rules.not_set.title')}
                    data-test="profit-not-set"
                >
                    {t('billing.profit_rules.not_set.body')}
                </Notice>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
                <div className="flex min-w-0 items-center gap-2.5">
                    <ShieldCheck
                        className="text-brand size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span className="font-medium">
                        {t('billing.profit_rules.general')}
                    </span>
                </div>
                <dl className="flex flex-wrap items-center gap-x-5 gap-y-1 text-sm">
                    <div className="flex gap-1.5">
                        <dt className="text-muted-foreground">
                            {t('billing.profit_rules.minimum_profit')}
                        </dt>
                        <dd className="tabular-nums">{general.profit}</dd>
                    </div>
                    <div className="flex gap-1.5">
                        <dt className="text-muted-foreground">
                            {t('billing.profit_rules.operational_cost')}
                        </dt>
                        <dd className="tabular-nums">{general.running}</dd>
                    </div>
                </dl>
                {canEdit && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setEditing({ kind: 'general' })}
                        data-test="profit-general-edit"
                    >
                        <Pencil aria-hidden="true" />
                        {t('billing.profit_rules.edit')}
                    </Button>
                )}
            </div>

            <div>
                <h3 className="mb-2 text-sm font-medium">
                    {t('billing.profit_rules.overrides')}
                </h3>
                {protection.overrides.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('billing.profit_rules.no_overrides')}
                    </p>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {protection.overrides.map((override) => {
                            const shown = figures(override);

                            return (
                                <li
                                    key={override.id}
                                    className="flex flex-wrap items-center justify-between gap-3 px-3 py-2.5 text-sm"
                                >
                                    <div className="flex min-w-0 items-center gap-2">
                                        <StatusPill
                                            tone="neutral"
                                            label={t(
                                                `billing.profit_rules.target.${override.target}`,
                                            )}
                                        />
                                        <span className="truncate font-medium">
                                            {override.label}
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-x-5 gap-y-1">
                                        {override.coupons_allowed ? (
                                            <>
                                                <span className="tabular-nums">
                                                    {shown.profit}
                                                </span>
                                                <span className="text-muted-foreground tabular-nums">
                                                    {shown.running}
                                                </span>
                                            </>
                                        ) : (
                                            <StatusPill
                                                tone="warning"
                                                label={t(
                                                    'billing.profit_rules.no_coupons',
                                                )}
                                            />
                                        )}
                                        {canEdit && (
                                            <div className="flex gap-1">
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-8"
                                                    aria-label={t(
                                                        'billing.profit_rules.edit',
                                                    )}
                                                    onClick={() =>
                                                        setEditing({
                                                            kind: 'override',
                                                            target: override.target,
                                                            id:
                                                                override.target_id ??
                                                                '',
                                                            figures: override,
                                                        })
                                                    }
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </Button>
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-8"
                                                    aria-label={t(
                                                        'billing.profit_rules.remove',
                                                    )}
                                                    onClick={() =>
                                                        void remove(override)
                                                    }
                                                >
                                                    <Trash2 aria-hidden="true" />
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>

            {editing !== null && (
                <RuleDialog
                    key={
                        editing.kind === 'general'
                            ? 'general'
                            : `${editing.target}-${editing.id}`
                    }
                    editing={editing}
                    general={protection.general}
                    products={products}
                    categories={categories}
                    onClose={() => setEditing(null)}
                />
            )}
        </SectionCard>
    );
}

function RuleDialog({
    editing,
    general,
    products,
    categories,
    onClose,
}: {
    editing: Editing;
    general: Figures | null;
    products: PartnerOption[];
    categories: PartnerOption[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const isGeneral = editing.kind === 'general';
    const start = isGeneral ? general : editing.figures;
    const form = useForm({
        target: isGeneral ? 'category' : editing.target,
        id: isGeneral ? '' : editing.id,
        minimum_profit: start?.minimum_profit?.amount ?? '',
        minimum_profit_percent: start?.minimum_profit_percent ?? '',
        operational_cost: start?.operational_cost?.amount ?? '',
        coupons_allowed: start?.coupons_allowed ?? true,
    });
    const { data, setData, errors, processing } = form;
    const options = data.target === 'product' ? products : categories;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };

        if (isGeneral) {
            form.put(WholesaleProfitRuleController.general.url(), options);
        } else {
            form.post(WholesaleProfitRuleController.store.url(), options);
        }
    };

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {isGeneral
                            ? t('billing.profit_rules.general')
                            : t('billing.profit_rules.add')}
                    </DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    {!isGeneral && (
                        <div className="grid gap-4 sm:grid-cols-[8rem_minmax(0,1fr)]">
                            <FormField
                                label={t(
                                    'billing.profit_rules.target.category',
                                )}
                            >
                                {(props) => (
                                    <NativeSelect
                                        {...props}
                                        aria-label={t(
                                            'billing.profit_rules.target.category',
                                        )}
                                        value={data.target}
                                        disabled={editing.id !== ''}
                                        onChange={(event) => {
                                            setData(
                                                'target',
                                                event.target.value as
                                                    | 'category'
                                                    | 'product',
                                            );
                                            setData('id', '');
                                        }}
                                    >
                                        <option value="category">
                                            {t(
                                                'billing.profit_rules.target.category',
                                            )}
                                        </option>
                                        <option value="product">
                                            {t(
                                                'billing.profit_rules.target.product',
                                            )}
                                        </option>
                                    </NativeSelect>
                                )}
                            </FormField>
                            <FormField
                                label={t(
                                    `billing.profit_rules.target.${data.target}`,
                                )}
                                error={errors.id}
                                required
                            >
                                {(props) => (
                                    <SearchSelect
                                        id={props.id}
                                        value={data.id}
                                        invalid={Boolean(errors.id)}
                                        disabled={editing.id !== ''}
                                        options={options.map((one) => ({
                                            id: one.value,
                                            label: one.label,
                                            note: one.note ?? undefined,
                                            words: one.note
                                                ? [one.note]
                                                : undefined,
                                        }))}
                                        onSelect={(option) =>
                                            setData('id', option.id)
                                        }
                                    />
                                )}
                            </FormField>
                        </div>
                    )}
                    {!isGeneral && (
                        <div className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm">
                            {t('billing.profit_rules.coupons_allowed')}
                            <ToggleSwitch
                                checked={data.coupons_allowed}
                                label={t(
                                    'billing.profit_rules.coupons_allowed',
                                )}
                                onCheckedChange={(checked) =>
                                    setData('coupons_allowed', checked)
                                }
                            />
                        </div>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Figure
                            label={t('billing.profit_rules.minimum_profit')}
                            unit="৳"
                            value={data.minimum_profit}
                            error={errors.minimum_profit}
                            placeholder={
                                isGeneral
                                    ? undefined
                                    : t('billing.profit_rules.follows')
                            }
                            onValue={(value) =>
                                setData('minimum_profit', value)
                            }
                        />
                        <Figure
                            label={t(
                                'billing.profit_rules.minimum_profit_percent',
                            )}
                            unit="%"
                            value={data.minimum_profit_percent}
                            error={errors.minimum_profit_percent}
                            placeholder={
                                isGeneral
                                    ? undefined
                                    : t('billing.profit_rules.follows')
                            }
                            onValue={(value) =>
                                setData('minimum_profit_percent', value)
                            }
                        />
                        <Figure
                            label={t('billing.profit_rules.operational_cost')}
                            unit="৳"
                            value={data.operational_cost}
                            error={errors.operational_cost}
                            required={isGeneral}
                            placeholder={
                                isGeneral
                                    ? undefined
                                    : t('billing.profit_rules.follows')
                            }
                            onValue={(value) =>
                                setData('operational_cost', value)
                            }
                        />
                    </div>
                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={processing}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                processing || (!isGeneral && data.id === '')
                            }
                            data-test="profit-rule-save"
                        >
                            {processing && <Spinner className="size-3.5" />}
                            {t('billing.profit_rules.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Figure({
    label,
    unit,
    value,
    error,
    required,
    placeholder,
    onValue,
}: {
    label: string;
    unit: '৳' | '%';
    value: string;
    error?: string;
    required?: boolean;
    placeholder?: string;
    onValue: (value: string) => void;
}) {
    return (
        <FormField label={label} error={error} required={required}>
            {(props) => (
                <div className="relative">
                    <span
                        aria-hidden="true"
                        className={
                            unit === '%'
                                ? 'text-muted-foreground pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm'
                                : 'text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm'
                        }
                    >
                        {unit}
                    </span>
                    <Input
                        {...props}
                        inputMode="decimal"
                        value={value}
                        placeholder={placeholder}
                        className={unit === '%' ? 'pr-8' : 'pl-7'}
                        onChange={(event) => onValue(event.target.value)}
                    />
                </div>
            )}
        </FormField>
    );
}
