import { Head } from '@inertiajs/react';
import { ArrowLeft, RotateCcw } from '@/components/icons';
import BackLink from '@/components/back-link';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { RestrictedPage } from '@/components/restrictions/restricted-state';
import NewOrderForm from '@/components/store-order-form/new-order-form';
import type { NewOrderFormData } from '@/components/store-order-form/new-order-form';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { RestrictedPageProp } from '@/lib/restrictions';

/**
 * The New order form at its own address. Every button opens it in a popup
 * instead ({@see NewOrderPopup}, D141); this is what a bookmark, a refresh or
 * "open in a new tab" finds.
 *
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function NewStoreOrder({
    restricted,
    ...data
}: NewOrderFormData & { restricted?: RestrictedPageProp }) {
    const { t } = useTranslation();

    if (restricted) {
        return (
            <RestrictedPage
                title={t('store_orders.create.page_title')}
                restriction={restricted}
            />
        );
    }

    return (
        <NewOrderForm {...data}>
            {({ body, startOver }) => (
                <>
                    <Head title={t('store_orders.create.page_title')} />

                    <PageContainer>
                        <PageHeader
                            title={t('store_orders.create.page_title')}
                            description={t('store_orders.create.description')}
                            actions={
                                <>
                                    <Button asChild variant="outline" size="sm">
                                        <BackLink href={data.urls.back}>
                                            <ArrowLeft aria-hidden="true" />
                                            {t('store_orders.create.back')}
                                        </BackLink>
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={startOver}
                                    >
                                        <RotateCcw aria-hidden="true" />
                                        {t('store_orders.create.start_over')}
                                    </Button>
                                </>
                            }
                        />
                        {body}
                    </PageContainer>
                </>
            )}
        </NewOrderForm>
    );
}
