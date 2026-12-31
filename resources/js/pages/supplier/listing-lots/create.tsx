import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { index, store } from '@/routes/supplier/listing-lots';

function SupplierListingLotCreatePage() {
    const { t } = useTranslation();

    const form = useForm({
        title: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.post(store().url);
    };

    return (
        <>
            <Head title={t('supplier.listing_lots.create_title')} />

            <PageContainer width="narrow">
                <form onSubmit={submit} className="space-y-4 sm:space-y-6">
                    <PageHeader
                        title={t('supplier.listing_lots.create_title')}
                        description={t(
                            'supplier.listing_lots.create_description',
                        )}
                        back={{
                            href: index(),
                            label: t('supplier.nav.listing_lots'),
                        }}
                    />

                    <SectionCard title={t('supplier.listing_lots.batch_title')}>
                        <FormField
                            label={t('supplier.listing_lots.batch_title')}
                            error={form.errors.title}
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    value={form.data.title}
                                    onChange={(e) =>
                                        form.setData('title', e.target.value)
                                    }
                                    placeholder={t('placeholder.batch')}
                                />
                            )}
                        </FormField>
                    </SectionCard>

                    <SubmitButton processing={form.processing}>
                        {t('supplier.listing_lots.start')}
                    </SubmitButton>
                </form>
            </PageContainer>
        </>
    );
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function SupplierListingLotCreate(
    props: Record<string, never> & { restricted?: RestrictedPageProp },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('supplier.listing_lots.create_title')}
                restriction={props.restricted}
            />
        );
    }

    return <SupplierListingLotCreatePage />;
}
