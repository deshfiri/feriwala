import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CreditCard } from '@/components/icons';
import PayoutMethodController from '@/actions/App/Http/Controllers/Erp/PayoutMethodController';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import ArchivePayoutMethodDialog from '@/pages/erp/payout-methods/archive-payout-method-dialog';
import PayoutMethodDialog from '@/pages/erp/payout-methods/payout-method-dialog';

export type PayoutMethodRow = {
    id: string;
    type: string;
    type_label: string;
    label: string;
    masked_number: string;
    bank_name: string | null;
    branch_name: string | null;
    is_default: boolean;
    is_active: boolean;
    status_label: string;
    verified_at: string | null;
    created_at: string;
};

export type PayoutTypeOption = {
    value: string;
    label: string;
    fields: string[];
};

export type PayoutPanelProps = {
    methods: PayoutMethodRow[];
    types: PayoutTypeOption[];
    can: { create: boolean };
};

/**
 * A business account's payout methods: add one, edit it, make it the default,
 * archive it. Shown on the Withdrawals page, where a Partner adds a method and
 * withdraws to it, and on the payout methods page.
 */
export default function PayoutMethodsPanel({
    methods,
    types,
    can,
}: PayoutPanelProps) {
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<PayoutMethodRow | null>(null);
    const [archiving, setArchiving] = useState<PayoutMethodRow | null>(null);

    const active = methods.filter((method) => method.is_active);

    return (
        <div className="space-y-4" data-test="payout-methods-panel">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-muted-foreground text-sm">
                    {t('payout.index.description')}
                </p>
                {can.create && (
                    <Button
                        size="sm"
                        onClick={() => setCreating(true)}
                        // The row's one action: the width of a phone, as a
                        // page's own header action is there.
                        className="w-full sm:w-auto"
                    >
                        {t('payout.index.add')}
                    </Button>
                )}
            </div>

            {active.length === 0 ? (
                <EmptyState
                    icon={CreditCard}
                    title={t('payout.index.empty_title')}
                    description={t('payout.index.empty_description')}
                />
            ) : (
                <ul className="grid gap-4 sm:grid-cols-2">
                    {active.map((method) => (
                        <li
                            key={method.id}
                            className="border-border bg-card space-y-3 rounded-lg border p-4"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="truncate font-medium">
                                        {method.label}
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        {method.type_label} ·{' '}
                                        {method.masked_number}
                                    </div>
                                    {method.bank_name && (
                                        <div className="text-muted-foreground text-xs">
                                            {method.bank_name}
                                            {method.branch_name
                                                ? ` · ${method.branch_name}`
                                                : ''}
                                        </div>
                                    )}
                                </div>
                                {method.is_default && (
                                    <StatusPill
                                        tone="success"
                                        label={t('payout.index.default')}
                                    />
                                )}
                            </div>

                            <p className="text-muted-foreground text-xs">
                                {method.verified_at
                                    ? t('payout.index.verified')
                                    : t('payout.index.not_verified')}
                            </p>

                            <div className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setEditing(method)}
                                >
                                    {t('payout.index.edit')}
                                </Button>
                                {!method.is_default && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            router.post(
                                                PayoutMethodController.setDefault.url(
                                                    method.id,
                                                ),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t('payout.index.make_default')}
                                    </Button>
                                )}
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setArchiving(method)}
                                >
                                    {t('payout.index.archive')}
                                </Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <PayoutMethodDialog
                open={creating}
                onOpenChange={setCreating}
                types={types}
            />

            <PayoutMethodDialog
                key={editing?.id ?? 'editing-none'}
                open={editing !== null}
                onOpenChange={(open) => {
                    if (!open) setEditing(null);
                }}
                types={types}
                method={editing ?? undefined}
            />

            <ArchivePayoutMethodDialog
                open={archiving !== null}
                onOpenChange={(open) => {
                    if (!open) setArchiving(null);
                }}
                method={archiving}
            />
        </div>
    );
}
