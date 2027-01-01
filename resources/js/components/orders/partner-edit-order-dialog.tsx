import type { AddressPlace } from '@/components/address-book/area-picker';
import type { DiallingCode } from '@/components/forms/phone-field';
import OrderEditorDialog, {
    type OrderEditorAmend,
} from '@/components/orders/order-editor-dialog';
import { useTranslation } from '@/hooks/use-translation';

type Fields = Record<string, string | null>;

/**
 * What a business's own "Edit order" starts from
 * (App\Domain\Order\Queries\PartnerOrderEditor): who the order is for, where
 * it goes and the note, and — on a cash-on-delivery storefront order — its
 * products, their prices and the discount.
 */
export type PartnerOrderEditorData = {
    /** Where a details-only change is saved (an order whose products stay as they are). */
    url: string;
    /** What such a change would come to: an address in another zone may cost more or less (D161). */
    preview_url?: string | null;
    number: number;
    can_edit: boolean;
    closed_message: string | null;
    form: {
        customer: Fields | null;
        shipping_address: Fields | null;
        billing_address: Fields | null;
        customer_note: string | null;
    };
    places: {
        shipping_address: AddressPlace | null;
        billing_address: AddressPlace | null;
    };
    dialling_codes: DiallingCode[];
    /** The Products and Pricing tabs, while they may still be changed here. */
    amend?:
        | (OrderEditorAmend & {
              can: {
                  revise_items: boolean;
                  revise_prices: boolean;
                  edit_delivery: boolean;
              };
              urls: { preview: string; save: string; products: string };
          })
        | null;
};

/**
 * "Edit order" for the business that owns the order: Banij staff's editor,
 * holding only what the business may change. On a cash-on-delivery storefront
 * order that is the customer, the address, the products, their prices (within
 * Banij's limits) and the discount; otherwise the customer and address. The
 * server refuses any change once the order reaches processing. Every save is
 * one recorded revision with a reason.
 */
export default function PartnerEditOrderDialog({
    editor,
    reference,
    size = 'default',
}: {
    editor: PartnerOrderEditorData;
    reference: string;
    size?: 'default' | 'sm';
}) {
    const { t } = useTranslation();
    const amend = editor.amend ?? null;

    return (
        <OrderEditorDialog
            reference={reference}
            details={editor}
            amend={amend}
            can={{
                edit_customer: true,
                edit_address: true,
                revise_items: amend?.can.revise_items ?? false,
                revise_prices: amend?.can.revise_prices ?? false,
                edit_delivery: amend?.can.edit_delivery ?? false,
            }}
            urls={
                amend
                    ? {
                          save: {
                              url: amend.urls.save,
                              method: 'post' as const,
                          },
                          preview: {
                              url: amend.urls.preview,
                              method: 'post' as const,
                          },
                          products: amend.urls.products,
                      }
                    : {
                          save: { url: editor.url, method: 'post' as const },
                          preview: editor.preview_url
                              ? {
                                    url: editor.preview_url,
                                    method: 'post' as const,
                                }
                              : null,
                          products: null,
                      }
            }
            description={
                amend === null
                    ? t('orders.partner_view.edit_description')
                    : amend.can.revise_prices
                      ? t('orders.amend.partner_description')
                      : t('orders.amend.partner_products_description')
            }
            size={size}
        />
    );
}
