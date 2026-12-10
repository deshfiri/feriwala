import DetailList, { DetailItem } from '@/components/detail-list';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import UndeliveredPanel, {
    type UndeliveredOrder,
} from '@/pages/admin/orders/undelivered-panel';
import DeliveryOutcomeDialog, {
    type DeliveryPanel,
} from '@/pages/admin/orders/delivery-outcome-dialog';

type OutcomeRow = {
    id: string;
    revision: number;
    outcome_label: string;
    source: string;
    original_cod: Money;
    collected_cod: Money | null;
    cod_adjustment: Money;
    adjustment_reason: string | null;
    delivery_charge_collected: Money | null;
    return_status_label: string;
    return_charge: Money;
    return_charge_percent: string | null;
    responsibility_label: string | null;
    courier_reference: string | null;
    remarks: string | null;
    recorded_by: string | null;
    recorded_at: string;
};

type ChargeRow = {
    id: string;
    kind_label: string;
    party_label: string;
    amount: Money;
    status_label: string;
    tone: StatusTone;
    is_reversal: boolean;
};

export type DeliverySettlement = DeliveryPanel & {
    history: OutcomeRow[];
    charges: ChargeRow[];
    /** Set when the order did not reach its customer (D56). */
    undelivered?: UndeliveredOrder | null;
};

/**
 * Delivery and settlement (D55): what staff confirmed happened to the parcel,
 * revision by revision, and every charge it raised with where that stands.
 * Read-only history; changes go through "Update delivery status".
 */
export default function DeliverySettlementPanel({
    orderId,
    settlement,
}: {
    orderId: string;
    settlement: DeliverySettlement;
}) {
    const { t } = useTranslation();
    const latest = settlement.history[0] ?? null;

    return (
        <SectionCard
            title={t('delivery_outcome.ui.panel_title')}
            actions={
                settlement.can_record ? (
                    <DeliveryOutcomeDialog
                        orderId={orderId}
                        panel={settlement}
                    />
                ) : undefined
            }
        >
            {settlement.undelivered && (
                <div className="mb-5">
                    <UndeliveredPanel
                        orderId={orderId}
                        undelivered={settlement.undelivered}
                        online={settlement.payment_method === 'online'}
                        responsibilities={settlement.responsibilities}
                    />
                </div>
            )}

            {latest === null ? (
                <p className="text-muted-foreground text-sm">
                    {t('delivery_outcome.ui.panel_empty')}
                </p>
            ) : (
                <div className="space-y-5">
                    <DetailList>
                        <DetailItem label={t('delivery_outcome.ui.new_status')}>
                            {latest.outcome_label}
                        </DetailItem>
                        <DetailItem
                            label={t('delivery_outcome.ui.original_cod')}
                        >
                            <MoneyAmount
                                amount={latest.original_cod}
                                direction="neutral"
                            />
                        </DetailItem>
                        {latest.collected_cod && (
                            <DetailItem
                                label={t('delivery_outcome.ui.collected_cod')}
                            >
                                <MoneyAmount
                                    amount={latest.collected_cod}
                                    direction="neutral"
                                />
                            </DetailItem>
                        )}
                        {latest.adjustment_reason && (
                            <DetailItem
                                label={t(
                                    'delivery_outcome.preview.cod_adjustment',
                                )}
                            >
                                <MoneyAmount
                                    amount={latest.cod_adjustment}
                                    direction="neutral"
                                />{' '}
                                — {latest.adjustment_reason}
                            </DetailItem>
                        )}
                        {latest.delivery_charge_collected && (
                            <DetailItem
                                label={t(
                                    'delivery_outcome.ui.delivery_collected',
                                )}
                            >
                                <MoneyAmount
                                    amount={latest.delivery_charge_collected}
                                    direction="neutral"
                                />
                            </DetailItem>
                        )}
                        <DetailItem
                            label={t('delivery_outcome.ui.return_status', {
                                percent: latest.return_charge_percent ?? '0',
                            })}
                        >
                            {latest.return_status_label}
                        </DetailItem>
                        {latest.responsibility_label && (
                            <DetailItem
                                label={t('delivery_outcome.ui.responsibility')}
                            >
                                {latest.responsibility_label}
                            </DetailItem>
                        )}
                        {latest.courier_reference && (
                            <DetailItem
                                label={t(
                                    'delivery_outcome.ui.courier_reference',
                                )}
                            >
                                {latest.courier_reference}
                            </DetailItem>
                        )}
                        {latest.remarks && (
                            <DetailItem
                                label={t('delivery_outcome.ui.remarks')}
                            >
                                {latest.remarks}
                            </DetailItem>
                        )}
                    </DetailList>

                    {settlement.charges.length > 0 && (
                        <div className="space-y-2">
                            <h3 className="text-sm font-semibold">
                                {t('delivery_outcome.ui.charges')}
                            </h3>
                            <ul className="divide-y text-sm">
                                {settlement.charges.map((charge) => (
                                    <li
                                        key={charge.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                                    >
                                        <span>
                                            {charge.kind_label} —{' '}
                                            {charge.party_label}
                                        </span>
                                        <span className="flex items-center gap-3">
                                            <MoneyAmount
                                                amount={charge.amount}
                                                direction={
                                                    charge.is_reversal
                                                        ? 'credit'
                                                        : 'debit'
                                                }
                                            />
                                            <StatusPill
                                                tone={charge.tone}
                                                label={charge.status_label}
                                            />
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {settlement.history.length > 1 && (
                        <div className="space-y-2">
                            <h3 className="text-sm font-semibold">
                                {t('delivery_outcome.ui.history')}
                            </h3>
                            <ul className="text-muted-foreground space-y-1 text-sm">
                                {settlement.history.map((row) => (
                                    <li key={row.id}>
                                        {t('delivery_outcome.ui.revision', {
                                            revision: String(row.revision),
                                        })}
                                        : {row.outcome_label}
                                        {row.recorded_by &&
                                            ` · ${t('delivery_outcome.ui.recorded_by', { name: row.recorded_by })}`}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            )}
        </SectionCard>
    );
}
