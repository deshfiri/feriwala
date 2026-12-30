import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Lock, Pencil, Plus, Trash2 } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import SubmitButton from '@/components/forms/submit-button';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { archive, index } from '@/routes/supplier/listing-lots';
import { archive as archiveEntry } from '@/routes/supplier/listing-lots/items';
import { store as submission } from '@/routes/supplier/listing-lots/submission';
import ListingLotEntryDialog from './entry-dialog';
import ListingLotMediaManager from './media-manager';
import type { AttributeOption, Lot, LotEntry } from './types';

export default function SupplierListingLotWorkspace({
    lot,
    options,
}: {
    lot: Lot;
    options: {
        categories: { value: string; label: string }[];
        brands: { value: string; label: string }[];
        attributes: AttributeOption[];
    };
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const [editing, setEditing] = useState<LotEntry | null | 'new'>(null);

    const remove = async (entry: LotEntry) => {
        if (
            !(await confirm({
                confirmLabel: t('supplier.listing_lots.workspace.remove_entry'),
            }))
        ) {
            return;
        }

        router.post(
            archiveEntry([lot.id, entry.id]).url,
            {},
            { preserveScroll: true },
        );
    };

    return (
        <>
            <Head title={lot.title ?? lot.reference} />

            <PageContainer width="narrow">
                <PageHeader
                    title={lot.title ?? lot.reference}
                    description={lot.reference}
                    back={{
                        href: index(),
                        label: t('supplier.nav.listing_lots'),
                    }}
                    meta={
                        <StatusPill
                            tone={lot.status_tone}
                            label={lot.status_label}
                        />
                    }
                />

                {lot.is_draft && (
                    <p className="text-muted-foreground text-sm">
                        {t('supplier.listing_lots.workspace.draft_notice')}
                    </p>
                )}

                {lot.entries.map((entry) => (
                    <SectionCard
                        key={entry.id}
                        title={entry.product_name}
                        badge={
                            <StatusPill
                                tone={entry.status_tone}
                                label={entry.status_label}
                            />
                        }
                        actions={
                            <>
                                {entry.is_editable && (
                                    <>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setEditing(entry)}
                                        >
                                            <Pencil
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            {t('common.actions.edit')}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => remove(entry)}
                                        >
                                            <Trash2
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            {t(
                                                'supplier.listing_lots.workspace.remove_entry',
                                            )}
                                        </Button>
                                    </>
                                )}
                            </>
                        }
                    >
                        <div className="space-y-4">
                            {entry.decision_note && (
                                <p className="text-sm">{entry.decision_note}</p>
                            )}

                            <ul className="divide-border divide-y">
                                {entry.items.map((item) => (
                                    <li
                                        key={item.id}
                                        className="space-y-1 py-3 first:pt-0 last:pb-0"
                                    >
                                        {/* On a phone the pill keeps to the
                                            top right and the name wraps
                                            beside it, the same on every row. */}
                                        <div className="flex items-start justify-between gap-2 sm:flex-wrap sm:items-center">
                                            <span className="min-w-0 text-sm font-medium">
                                                {item.variant_label ??
                                                    entry.product_name}{' '}
                                                ·{' '}
                                                {/* A code moves to the next
                                                    line whole rather than
                                                    splitting at its hyphen. */}
                                                <span className="inline-block max-w-full break-words">
                                                    {item.supplier_sku}
                                                </span>
                                            </span>
                                            <StatusPill
                                                tone="neutral"
                                                label={item.supply_mode_label}
                                            />
                                        </div>
                                        <p className="text-muted-foreground text-sm">
                                            <span className="inline-block">
                                                {t(
                                                    'supplier.listings.supplier_rate',
                                                )}
                                                :{' '}
                                                <MoneyAmount
                                                    amount={item.supplier_rate}
                                                />
                                            </span>
                                            {item.supply_mode ===
                                                'ready_stock' &&
                                                item.available_quantity !==
                                                    null && (
                                                    <>
                                                        {' '}
                                                        ·{' '}
                                                        <span className="inline-block">
                                                            {t(
                                                                'supplier.listings.available_quantity',
                                                            )}
                                                            :{' '}
                                                            {item.available_quantity.toLocaleString(
                                                                locale,
                                                            )}
                                                        </span>
                                                    </>
                                                )}
                                            {item.supply_mode !==
                                                'ready_stock' &&
                                                item.fulfilment_capacity !==
                                                    null && (
                                                    <>
                                                        {' '}
                                                        ·{' '}
                                                        <span className="inline-block">
                                                            {t(
                                                                'supplier.listing_lots.supply_mode.fulfilment_capacity',
                                                            )}
                                                            :{' '}
                                                            {item.fulfilment_capacity.toLocaleString(
                                                                locale,
                                                            )}
                                                        </span>
                                                    </>
                                                )}
                                        </p>
                                    </li>
                                ))}
                            </ul>

                            <ListingLotMediaManager
                                listingId={entry.id}
                                items={entry.media}
                            />
                        </div>
                    </SectionCard>
                ))}

                {lot.is_draft && (
                    <Button
                        variant="outline"
                        className="w-full sm:w-auto"
                        onClick={() => setEditing('new')}
                    >
                        <Plus className="size-4" aria-hidden="true" />
                        {t('supplier.listing_lots.workspace.add_entry')}
                    </Button>
                )}

                {lot.entries.length > 0 ? (
                    // The full width on a phone, as a form's last button is.
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        <Form {...submission.form(lot.id)}>
                            {({ processing, errors }) => (
                                <div className="space-y-2">
                                    <SubmitButton processing={processing}>
                                        {t(
                                            'supplier.listing_lots.workspace.submit_batch',
                                        )}
                                    </SubmitButton>
                                    {errors.lot && (
                                        <p
                                            role="alert"
                                            className="text-danger text-sm font-medium"
                                        >
                                            {errors.lot}
                                        </p>
                                    )}
                                </div>
                            )}
                        </Form>
                    </div>
                ) : (
                    lot.is_draft && (
                        <Form {...archive.form(lot.id)}>
                            {({ processing }) => (
                                <ConfirmButton
                                    type="submit"
                                    variant="outline"
                                    disabled={processing}
                                    aria-busy={processing || undefined}
                                    className="w-full gap-2 sm:w-auto"
                                    confirm={{
                                        confirmLabel: t(
                                            'supplier.listing_lots.workspace.discard_batch',
                                        ),
                                    }}
                                >
                                    {processing && (
                                        <Spinner className="size-3.5" />
                                    )}
                                    {t(
                                        'supplier.listing_lots.workspace.discard_batch',
                                    )}
                                </ConfirmButton>
                            )}
                        </Form>
                    )
                )}

                {!lot.is_draft && lot.entries.every((e) => !e.is_editable) && (
                    <p className="text-muted-foreground flex items-center gap-2 text-sm">
                        <Lock className="size-4" aria-hidden="true" />
                        {t('supplier.listing_lots.workspace.locked')}
                    </p>
                )}
            </PageContainer>

            {editing !== null && (
                <ListingLotEntryDialog
                    lotId={lot.id}
                    entry={editing === 'new' ? null : editing}
                    options={options}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
