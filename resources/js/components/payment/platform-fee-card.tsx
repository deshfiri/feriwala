import { useState } from 'react';
import { History } from '@/components/icons';
import EditCard, { EditForm } from '@/components/edit-card';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import PagedList from '@/components/paged-list';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

type Rate = { enabled: boolean; percent: string };

type CategoryRate = Rate & {
    category: string;
    label: string;
    /** What the rate comes to, worked out by the server. */
    example: { products: Money; fee: Money };
};

type RateChange = {
    id: number;
    label: string;
    /** Null for the rate the fee started at. */
    before: Rate | null;
    after: Rate;
    by: string | null;
    at: string;
};

export type PlatformFeeSettings = {
    rates: CategoryRate[];
    max: string;
    /** Newest first. */
    history: RateChange[];
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * The Platform fee (D140): Banij's share of what a sale's products come to, one
 * rate for each kind of sale, each switched on or off by itself. A change reaches
 * every order still awaiting payment and none that is paid, and every one is kept.
 */
export default function PlatformFeeCard({
    fee,
    canManage,
    form,
}: {
    fee: PlatformFeeSettings;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();
    const [showsHistory, setShowsHistory] = useState(false);
    const read = (rate: Rate) =>
        rate.enabled ? `${rate.percent}%` : t('platform_fee.settings.off');

    return (
        <>
            <EditCard
                canEdit={canManage}
                title={t('platform_fee.settings.title')}
                info={t('platform_fee.settings.description')}
                summary={fee.rates.map((rate) => ({
                    label: rate.label,
                    value: (
                        <>
                            {read(rate)}
                            {rate.enabled && (
                                <span className="text-muted-foreground ms-2 font-normal">
                                    {t('platform_fee.settings.example', {
                                        fee: rate.example.fee.formatted,
                                        products:
                                            rate.example.products.formatted,
                                    })}
                                </span>
                            )}
                        </>
                    ),
                }))}
                after={
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => setShowsHistory(true)}
                    >
                        <History aria-hidden="true" />
                        {t('platform_fee.settings.history')}
                    </Button>
                }
            >
                <EditForm
                    {...form}
                    options={{ preserveScroll: true }}
                    className="space-y-5"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-4 sm:grid-cols-2">
                                {fee.rates.map((rate) => (
                                    <RateFields
                                        key={rate.category}
                                        rate={rate}
                                        max={fee.max}
                                        error={
                                            errors[
                                                `rates.${rate.category}.percent`
                                            ]
                                        }
                                    />
                                ))}
                            </div>

                            <SubmitButton processing={processing}>
                                {t('common.actions.save')}
                            </SubmitButton>
                        </>
                    )}
                </EditForm>
            </EditCard>

            <Dialog open={showsHistory} onOpenChange={setShowsHistory}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {t('platform_fee.settings.history')}
                        </DialogTitle>
                        <DialogDescription className="sr-only">
                            {t('platform_fee.settings.title')}
                        </DialogDescription>
                    </DialogHeader>
                    <RateHistory changes={fee.history} read={read} />
                </DialogContent>
            </Dialog>
        </>
    );
}

/** One kind of sale: whether it is charged, and at what rate. */
function RateFields({
    rate,
    max,
    error,
}: {
    rate: CategoryRate;
    max: string;
    error?: string;
}) {
    const { t } = useTranslation();
    const [enabled, setEnabled] = useState(rate.enabled);
    const id = `platform-fee-${rate.category}`;
    const name = `rates[${rate.category}]`;

    return (
        <div className="space-y-3 rounded-lg border p-3">
            <div className="flex items-start justify-between gap-3">
                <span className="text-sm font-medium">{rate.label}</span>
                <ToggleSwitch
                    checked={enabled}
                    onCheckedChange={setEnabled}
                    label={t('platform_fee.settings.switch', {
                        category: rate.label,
                    })}
                />
            </div>
            <input
                type="hidden"
                name={`${name}[enabled]`}
                value={enabled ? '1' : '0'}
            />
            <div className="grid gap-1.5">
                <Label htmlFor={id}>{t('platform_fee.settings.percent')}</Label>
                <Input
                    id={id}
                    name={`${name}[percent]`}
                    type="number"
                    inputMode="decimal"
                    min={0}
                    max={max}
                    step="0.01"
                    defaultValue={rate.percent}
                    // Kept while the fee is off, so it is there when switched on again.
                    readOnly={!enabled}
                    required
                    aria-invalid={error ? true : undefined}
                    className="read-only:opacity-50"
                    placeholder="2.5"
                />
                <InputError message={error} />
            </div>
        </div>
    );
}

function RateHistory({
    changes,
    read,
}: {
    changes: RateChange[];
    read: (rate: Rate) => string;
}) {
    const { t, locale } = useTranslation();

    return (
        <PagedList items={changes} perPage={8} pageKey="platform_fee_page">
            {(rows) => (
                <ul className="divide-border divide-y">
                    {rows.map((change) => (
                        <li
                            key={change.id}
                            className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0"
                        >
                            <div className="min-w-0 text-sm">
                                <p className="font-medium">{change.label}</p>
                                <p className="tabular-nums">
                                    {change.before
                                        ? `${read(change.before)} → ${read(change.after)}`
                                        : change.after.enabled
                                          ? t(
                                                'platform_fee.settings.started_at',
                                                { rate: read(change.after) },
                                            )
                                          : t(
                                                'platform_fee.settings.started_off',
                                            )}
                                </p>
                            </div>
                            <div className="text-muted-foreground text-end text-xs max-sm:w-full max-sm:text-start">
                                <p className="tabular-nums">
                                    {new Date(change.at).toLocaleString(
                                        locale,
                                        {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        },
                                    )}
                                </p>
                                {change.by && <p>{change.by}</p>}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </PagedList>
    );
}
