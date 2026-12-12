import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import ProductPriceTierController from '@/actions/App/Http/Controllers/Admin/ProductPriceTierController';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { PriceTierScope, ProductDetail } from '@/types';
import TierRowsEditor, { filledTierRows, tierRow } from './tier-rows-editor';
import type { TierRow } from './tier-rows-editor';

type Props = {
    product: ProductDetail;
    scopes: PriceTierScope[];
    canEdit: boolean;
};

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-9 w-full rounded-md border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none sm:w-72';

/**
 * Quantity pricing for a product or one of its variations (§11.1).
 *
 * The table is saved whole, never row by row: each band only means something
 * against the band before it. Rows here are typed figures awaiting the server —
 * nothing on this screen works out what a quantity costs. The saved bands below
 * the editor are the server's own rendering, including the ones it no longer
 * charges because the base price was cut beneath them.
 */
export default function PriceTiersSection({ product, scopes, canEdit }: Props) {
    const { t } = useTranslation();
    const page = usePage<{ errors: Record<string, string> }>();
    const errors = page.props.errors ?? {};

    const [scopeId, setScopeId] = useState('');
    const scope =
        scopes.find((candidate) => (candidate.variant_id ?? '') === scopeId) ??
        scopes[0];

    const toRows = (source: PriceTierScope | undefined): TierRow[] =>
        (source?.tiers ?? []).map((tier) =>
            tierRow(String(tier.min_quantity), tier.unit_price.amount),
        );

    const [rows, setRows] = useState<TierRow[]>(() => toRows(scope));
    const [processing, setProcessing] = useState(false);

    // Re-seeded from the server whenever the scope changes or a save returns.
    useEffect(() => {
        setRows(toRows(scope));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [scope]);

    if (!scope) {
        return null;
    }

    const productScope = scopes[0];
    const inheritsProduct =
        scope.variant_id !== null &&
        scope.tiers.length === 0 &&
        productScope.tiers.length > 0;

    const saved = JSON.stringify(filledTierRows(toRows(scope)));
    const changed = JSON.stringify(filledTierRows(rows)) !== saved;

    const save = () =>
        router.put(
            ProductPriceTierController.update.url(product.id),
            {
                variant_id: scope.variant_id,
                tiers: filledTierRows(rows),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            },
        );

    return (
        <SectionCard
            title={t('catalog.tiers.title')}
            description={t('catalog.tiers.description')}
        >
            <div className="space-y-4">
                {scopes.length > 1 && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="tier-scope">
                            {t('catalog.tiers.scope')}
                        </Label>
                        <select
                            id="tier-scope"
                            value={scopeId}
                            onChange={(event) => setScopeId(event.target.value)}
                            className={selectClass}
                        >
                            {scopes.map((candidate) => (
                                <option
                                    key={candidate.variant_id ?? 'product'}
                                    value={candidate.variant_id ?? ''}
                                >
                                    {candidate.label ??
                                        t('catalog.tiers.whole_product')}
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                <p className="text-sm">
                    {t('catalog.tiers.base', {
                        amount: scope.base_price.formatted,
                    })}
                </p>

                {canEdit ? (
                    <TierRowsEditor
                        rows={rows}
                        onChange={setRows}
                        errors={errors}
                        emptyText={
                            inheritsProduct
                                ? t('catalog.tiers.uses_product')
                                : undefined
                        }
                        notApplying={scope.tiers
                            .filter((tier) => !tier.applies)
                            .map((tier) => tier.min_quantity)}
                    >
                        <Button
                            type="button"
                            size="sm"
                            disabled={processing || !changed}
                            onClick={save}
                        >
                            {t('catalog.tiers.save')}
                        </Button>
                        {changed && (
                            <span
                                className="text-muted-foreground text-xs"
                                data-test="tier-unsaved"
                            >
                                {t('catalog.tiers.unsaved')}
                            </span>
                        )}
                    </TierRowsEditor>
                ) : scope.tiers.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {inheritsProduct
                            ? t('catalog.tiers.uses_product')
                            : t('catalog.tiers.empty')}
                    </p>
                ) : (
                    <ul className="divide-border divide-y rounded-lg border">
                        {scope.tiers.map((tier) => (
                            <li
                                key={tier.min_quantity}
                                className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                            >
                                <span>
                                    {t('catalog.tiers.row', {
                                        quantity: tier.min_quantity,
                                    })}
                                </span>
                                <span className="flex flex-wrap items-center gap-2">
                                    <MoneyAmount amount={tier.unit_price} />
                                    {!tier.applies && (
                                        <StatusPill
                                            tone="warning"
                                            label={t(
                                                'catalog.tiers.no_longer_applies',
                                            )}
                                        />
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </SectionCard>
    );
}
