import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CreditCard } from '@/components/icons';
import PayoutMethodController from '@/actions/App/Http/Controllers/Supplier/PayoutMethodController';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import PayoutMethodDialog from '@/pages/supplier/payout-methods/payout-method-dialog';
import ArchivePayoutMethodDialog from '@/pages/supplier/payout-methods/archive-payout-method-dialog';

export type SupplierPayoutMethod = {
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

export type SupplierPayoutType = {
    value: string;
    label: string;
    fields: string[];
};

export type SupplierPayoutPanelProps = {
    methods: SupplierPayoutMethod[];
    types: SupplierPayoutType[];
};

/**
 * A vendor's payout methods: add one, edit it, make it the default, archive
 * it. Shown on the Withdrawals page, where the vendor adds a method and
 * withdraws to it, as the Partner panel does, and on the payout methods page.
 */
export default function SupplierPayoutMethodsPanel({
    methods,
    types,
}: SupplierPayoutPanelProps) {
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<SupplierPayoutMethod | null>(null);
    const [archiving, setArchiving] = useState<SupplierPayoutMethod | null>(
        null,
    );

    const active = methods.filter((method) => method.is_active);

    return (
        <div className="space-y-4" data-test="payout-methods-panel">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-muted-foreground text-sm">
                    {t('supplier.payout_methods.description')}
                </p>
                <Button
                    size="sm"
                    onClick={() => setCreating(true)}
                    className="w-full sm:w-auto"
                >
                    {t('supplier.payout_methods.add')}
                </Button>
            </div>

            {active.length === 0 ? (
                <EmptyState
                    icon={CreditCard}
                    title={t('supplier.payout_methods.empty_title')}
                    description={t('supplier.payout_methods.empty_description')}
                />
            ) : (
                <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2">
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
                                        label={t(
                                            'supplier.payout_methods.default',
                                        )}
                                    />
                                )}
                            </div>

                            <p className="text-muted-foreground text-xs">
                                {method.verified_at
                                    ? t('supplier.payout_methods.verified')
                                    : t('supplier.payout_methods.not_verified')}
                            </p>

                            <div className="flex flex-wrap gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setEditing(method)}
                                >
                                    {t('supplier.payout_methods.edit')}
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
                                        {t(
                                            'supplier.payout_methods.make_default',
                                        )}
                                    </Button>
                                )}
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setArchiving(method)}
                                >
                                    {t('supplier.payout_methods.archive')}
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
