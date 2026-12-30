import { Form, Head, Link } from '@inertiajs/react';
import { Lock } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import SubmitButton from '@/components/forms/submit-button';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { archive, edit, index } from '@/routes/supplier/listings';
import { store as submission } from '@/routes/supplier/listings/submission';

type Listing = {
    id: string;
    reference: string;
    product_name: string;
    description: string | null;
    category_suggestion: string | null;
    brand_suggestion: string | null;
    supplier_note: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    is_editable: boolean;
    decision_note: string | null;
    items: {
        id: string;
        variant_label: string | null;
        supplier_sku: string;
        supplier_rate: Money;
        available_quantity: number;
        minimum_supply_quantity: number;
        lead_time_days: number | null;
        warranty: string | null;
        return_conditions: string | null;
        status_label: string;
        status_tone: StatusTone;
        decision_note: string | null;
    }[];
    status_history: {
        previous_status: string | null;
        new_status: string;
        reason: string | null;
        public_note: string | null;
        changed_at: string;
    }[];
};

export default function SupplierListingShow({ listing }: { listing: Listing }) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={listing.product_name} />

            <PageContainer width="narrow">
                <PageHeader
                    title={listing.product_name}
                    description={listing.reference}
                    back={{
                        href: index(),
                        label: t('supplier.nav.listings'),
                    }}
                    meta={
                        <StatusPill
                            tone={listing.status_tone}
                            label={listing.status_label}
                        />
                    }
                    actions={
                        listing.is_editable && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={edit(listing.id)}>
                                    {t('supplier.listings.edit')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {listing.decision_note && (
                    <SectionCard title={t('supplier.listings.reviewer_note')}>
                        <p className="text-sm">{listing.decision_note}</p>
                    </SectionCard>
                )}

                <SectionCard title={t('supplier.listings.variations')}>
                    <ul className="divide-border divide-y">
                        {listing.items.map((item) => (
                            <li
                                key={item.id}
                                className="space-y-1 py-3 first:pt-0 last:pb-0"
                            >
                                {/* On a phone the pill keeps to the top
                                    right and the name wraps beside it, the
                                    same on every row. */}
                                <div className="flex items-start justify-between gap-2 sm:flex-wrap sm:items-center">
                                    <span className="min-w-0 text-sm font-medium">
                                        {item.variant_label ??
                                            listing.product_name}{' '}
                                        ·{' '}
                                        {/* A code moves to the next line
                                            whole rather than splitting at
                                            its hyphen. */}
                                        <span className="inline-block max-w-full break-words">
                                            {item.supplier_sku}
                                        </span>
                                    </span>
                                    <StatusPill
                                        tone={item.status_tone}
                                        label={item.status_label}
                                    />
                                </div>
                                <p className="text-muted-foreground text-sm">
                                    {/* Each figure stays whole; the line
                                        breaks between them, never inside. */}
                                    <span className="inline-block">
                                        {t('supplier.listings.supplier_rate')}:{' '}
                                        <MoneyAmount
                                            amount={item.supplier_rate}
                                        />
                                    </span>{' '}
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
                                </p>
                                {item.decision_note && (
                                    <p className="text-sm">
                                        {item.decision_note}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                </SectionCard>

                {listing.is_editable ? (
                    // One under the other, the full width, on a phone.
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        <Form {...submission.form(listing.id)}>
                            {({ processing, errors }) => (
                                <div className="space-y-2">
                                    <SubmitButton processing={processing}>
                                        {t('supplier.listings.submit')}
                                    </SubmitButton>
                                    {errors.listing && (
                                        <p
                                            role="alert"
                                            className="text-danger text-sm font-medium"
                                        >
                                            {errors.listing}
                                        </p>
                                    )}
                                </div>
                            )}
                        </Form>
                        {listing.status === 'draft' && (
                            <Form {...archive.form(listing.id)}>
                                {({ processing }) => (
                                    <ConfirmButton
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                        aria-busy={processing || undefined}
                                        className="w-full gap-2 sm:w-auto"
                                        confirm={{
                                            confirmLabel: t(
                                                'supplier.listings.archive',
                                            ),
                                        }}
                                    >
                                        {processing && (
                                            <Spinner className="size-3.5" />
                                        )}
                                        {t('supplier.listings.archive')}
                                    </ConfirmButton>
                                )}
                            </Form>
                        )}
                    </div>
                ) : (
                    <p className="text-muted-foreground flex items-center gap-2 text-sm">
                        <Lock className="size-4" aria-hidden="true" />
                        {t('supplier.listings.locked')}
                    </p>
                )}

                {listing.status_history.length > 0 && (
                    <SectionCard title={t('supplier.listings.history')}>
                        <ol className="divide-border divide-y text-sm">
                            {listing.status_history.map((change, position) => (
                                <li key={position} className="py-2">
                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span className="font-medium">
                                            {change.new_status}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {new Date(
                                                change.changed_at,
                                            ).toLocaleString(locale)}
                                        </span>
                                    </div>
                                    {change.public_note && (
                                        <p className="text-muted-foreground">
                                            {change.public_note}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}
