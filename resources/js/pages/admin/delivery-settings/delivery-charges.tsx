import { router } from '@inertiajs/react';
import DeliveryChargeController from '@/actions/App/Http/Controllers/Admin/DeliveryChargeController';
import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import MoneyField from '@/components/forms/money-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { ZoneCode } from './zones';

type Preview = {
    subtotal: Money;
    delivery: Money;
    is_free: boolean;
    delivery_tax: {
        amount: Money;
        label: string;
        is_inclusive: boolean;
    } | null;
    total: Money;
};

export type DeliveryRate = {
    key: ZoneCode;
    rule: {
        id: string;
        amount: Money;
        is_free: boolean;
        since: string;
    } | null;
    /** Wholesale's own charge; null while it pays the same. */
    wholesale: { amount: Money; is_free: boolean } | null;
    preview: Preview | null;
};

export type ChargesProps = {
    charges: {
        rates: DeliveryRate[];
        /** Every zone has a charge: customers can check out. */
        ready: boolean;
        weight: {
            included_kg: string;
            default_item_kg: string;
            per_kg: { zone: ZoneCode; amount: Money; is_set: boolean }[];
            /** Wholesale's own figures, each null while it is the normal one. */
            wholesale: {
                included_kg: string | null;
                per_kg: { zone: ZoneCode; amount: Money | null }[];
            };
        };
    };
    /** How many areas are in each zone. */
    areas: Record<ZoneCode, number> | null;
    canManage: boolean;
};

/**
 * What delivery costs, for customer orders and wholesale purchases alike (D160):
 * one charge per zone, and the extra per kilogram on a heavy order. Wholesale can
 * have its own of each; a box left empty is the normal one (D166). Every figure
 * — the example total included — is the server's; nothing here adds money up.
 */
export default function DeliveryCharges({
    charges,
    areas,
    canManage,
}: ChargesProps) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();

    const deactivate = async (rule: string) => {
        if (
            await confirm({
                description: t('delivery_charges.actions.deactivate_confirm'),
            })
        ) {
            router.delete(DeliveryChargeController.destroy.url(rule), {
                preserveScroll: true,
            });
        }
    };

    const card = (rate: DeliveryRate) => {
        const { rule, wholesale, preview } = rate;
        const tax = preview?.delivery_tax;

        return (
            <EditCard
                key={rate.key}
                title={t(`delivery_charges.rates.${rate.key}.title`)}
                canEdit={canManage}
                badge={
                    rule === null ? (
                        <StatusPill
                            tone="warning"
                            label={t('delivery_charges.not_set')}
                        />
                    ) : rule.is_free ? (
                        <StatusPill
                            tone="success"
                            label={t('delivery_charges.free')}
                        />
                    ) : null
                }
                summary={[
                    {
                        label: t('delivery_charges.form.amount'),
                        value: rule?.is_free
                            ? t('delivery_charges.free')
                            : rule?.amount.formatted,
                    },
                    {
                        label: t('delivery_charges.wholesale'),
                        value:
                            wholesale === null
                                ? t('delivery_charges.same_as_normal')
                                : wholesale.is_free
                                  ? t('delivery_charges.free')
                                  : wholesale.amount.formatted,
                    },
                    areas !== null && {
                        label: t('delivery_zones.areas.title'),
                        value: areas[rate.key].toLocaleString(locale),
                    },
                    rule !== null && {
                        label: t('delivery_zones.charges.since'),
                        value: new Date(rule.since).toLocaleDateString(locale, {
                            timeZone: 'Asia/Dhaka',
                        }),
                    },
                    preview !== null && {
                        label: t('delivery_zones.charges.example', {
                            subtotal: preview.subtotal.formatted,
                        }),
                        value: preview.total.formatted,
                    },
                    tax != null && {
                        label: t('delivery_charges.preview.delivery_tax', {
                            label: tax.label,
                        }),
                        value: tax.is_inclusive
                            ? t(
                                  'delivery_charges.preview.delivery_tax_included',
                              )
                            : tax.amount.formatted,
                    },
                ]}
            >
                <EditForm
                    {...DeliveryChargeController.store.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <input type="hidden" name="rate" value={rate.key} />

                            <FormField
                                label={t('delivery_charges.form.amount')}
                                hint={t('delivery_charges.form.amount_help')}
                                error={errors.amount ?? errors.rate}
                                required
                            >
                                {(field) => (
                                    <MoneyField
                                        {...field}
                                        name="amount"
                                        defaultValue={rule?.amount.amount ?? ''}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t(
                                    'delivery_charges.form.wholesale_amount',
                                )}
                                error={errors.wholesale_amount}
                            >
                                {(field) => (
                                    <MoneyField
                                        {...field}
                                        name="wholesale_amount"
                                        defaultValue={
                                            wholesale?.amount.amount ?? ''
                                        }
                                        placeholder={t(
                                            'delivery_charges.same_as_normal',
                                        )}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t('delivery_charges.form.note')}
                                error={errors.note}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="note"
                                        maxLength={500}
                                        placeholder={t('placeholder.note')}
                                    />
                                )}
                            </FormField>

                            <div className="flex flex-wrap justify-end gap-2">
                                {rule && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => void deactivate(rule.id)}
                                    >
                                        {t(
                                            'delivery_charges.actions.deactivate',
                                        )}
                                    </Button>
                                )}
                                <SubmitButton processing={processing}>
                                    {t('delivery_charges.form.save')}
                                </SubmitButton>
                            </div>
                        </>
                    )}
                </EditForm>
            </EditCard>
        );
    };

    const { weight } = charges;
    const wholesaleWeight = [
        weight.wholesale.included_kg !== null && {
            label: t('delivery_zones.weight.wholesale_included'),
            value: t('delivery_zones.weight.kg', {
                kg: weight.wholesale.included_kg,
            }),
        },
        ...weight.wholesale.per_kg.map(
            (zone) =>
                zone.amount !== null && {
                    label: t('delivery_zones.weight.wholesale_per_kg', {
                        zone: t(`status.delivery_area.${zone.zone}`),
                    }),
                    value: zone.amount.formatted,
                },
        ),
    ].filter((item) => item !== false);

    return (
        <div className="space-y-4 sm:space-y-6">
            {!charges.ready && (
                <Notice tone="warning">
                    {t('delivery_charges.customer_not_ready')}
                </Notice>
            )}

            <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-3">
                {charges.rates.map(card)}
            </div>

            <EditCard
                title={t('delivery_zones.weight.title')}
                info={t('delivery_zones.weight.description')}
                canEdit={canManage}
                badge={
                    <StatusPill
                        tone={
                            weight.per_kg.some((zone) => zone.is_set)
                                ? 'success'
                                : 'neutral'
                        }
                        label={t(
                            weight.per_kg.some((zone) => zone.is_set)
                                ? 'common.saved.on'
                                : 'common.saved.off',
                        )}
                    />
                }
                summary={[
                    {
                        label: t('delivery_zones.weight.included'),
                        value: t('delivery_zones.weight.kg', {
                            kg: weight.included_kg,
                        }),
                    },
                    {
                        label: t('delivery_zones.weight.default_item'),
                        value: t('delivery_zones.weight.kg', {
                            kg: weight.default_item_kg,
                        }),
                    },
                    ...weight.per_kg.map((zone) => ({
                        label: t('delivery_zones.weight.per_kg', {
                            zone: t(`status.delivery_area.${zone.zone}`),
                        }),
                        value: zone.is_set
                            ? zone.amount.formatted
                            : t('delivery_zones.weight.none'),
                    })),
                    ...(wholesaleWeight.length > 0
                        ? wholesaleWeight
                        : [
                              {
                                  label: t('delivery_charges.wholesale'),
                                  value: t('delivery_charges.same_as_normal'),
                              },
                          ]),
                ]}
            >
                <EditForm
                    {...DeliveryChargeController.weight.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    label={t('delivery_zones.weight.included')}
                                    hint={t(
                                        'delivery_zones.weight.included_help',
                                    )}
                                    error={errors.included_kg}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="included_kg"
                                            inputMode="decimal"
                                            className="tabular-nums"
                                            defaultValue={weight.included_kg}
                                            placeholder="1"
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t(
                                        'delivery_zones.weight.default_item',
                                    )}
                                    hint={t(
                                        'delivery_zones.weight.default_item_help',
                                    )}
                                    error={errors.default_item_kg}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="default_item_kg"
                                            inputMode="decimal"
                                            className="tabular-nums"
                                            defaultValue={
                                                weight.default_item_kg
                                            }
                                            placeholder="0.5"
                                        />
                                    )}
                                </FormField>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-3">
                                {weight.per_kg.map((zone) => (
                                    <FormField
                                        key={zone.zone}
                                        label={t(
                                            'delivery_zones.weight.per_kg',
                                            {
                                                zone: t(
                                                    `status.delivery_area.${zone.zone}`,
                                                ),
                                            },
                                        )}
                                        hint={t(
                                            'delivery_zones.weight.per_kg_help',
                                        )}
                                        error={
                                            (
                                                errors as Record<
                                                    string,
                                                    string | undefined
                                                >
                                            )[`per_kg_${zone.zone}`]
                                        }
                                        required
                                    >
                                        {(field) => (
                                            <MoneyField
                                                {...field}
                                                name={`per_kg_${zone.zone}`}
                                                defaultValue={
                                                    zone.amount.amount
                                                }
                                            />
                                        )}
                                    </FormField>
                                ))}
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    label={t(
                                        'delivery_zones.weight.wholesale_included',
                                    )}
                                    error={errors.wholesale_included_kg}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="wholesale_included_kg"
                                            inputMode="decimal"
                                            className="tabular-nums"
                                            defaultValue={
                                                weight.wholesale.included_kg ??
                                                ''
                                            }
                                            placeholder={t(
                                                'delivery_charges.same_as_normal',
                                            )}
                                        />
                                    )}
                                </FormField>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-3">
                                {weight.wholesale.per_kg.map((zone) => (
                                    <FormField
                                        key={zone.zone}
                                        label={t(
                                            'delivery_zones.weight.wholesale_per_kg',
                                            {
                                                zone: t(
                                                    `status.delivery_area.${zone.zone}`,
                                                ),
                                            },
                                        )}
                                        error={
                                            (
                                                errors as Record<
                                                    string,
                                                    string | undefined
                                                >
                                            )[`wholesale_per_kg_${zone.zone}`]
                                        }
                                    >
                                        {(field) => (
                                            <MoneyField
                                                {...field}
                                                name={`wholesale_per_kg_${zone.zone}`}
                                                defaultValue={
                                                    zone.amount?.amount ?? ''
                                                }
                                                placeholder={t(
                                                    'delivery_charges.same_as_normal',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                ))}
                            </div>

                            <div className="flex justify-end">
                                <SubmitButton processing={processing}>
                                    {t('common.actions.save')}
                                </SubmitButton>
                            </div>
                        </>
                    )}
                </EditForm>
            </EditCard>
        </div>
    );
}
