import OrderRevisionController from '@/actions/App/Http/Controllers/Admin/OrderRevisionController';
import OrderEditorDialog, {
    type OrderEditorAmend,
} from '@/components/orders/order-editor-dialog';
import type { OrderRevisionPanel } from '@/pages/admin/orders/editable-order-details';

/** What Banij staff's Edit order starts from (D38, amended 2026-11-26). */
export type OrderAmendPanel = OrderEditorAmend & {
    /** Where the product picker searches the order's storefront; null when nothing can be added. */
    products_url?: string | null;
};

/**
 * Banij staff's Edit order: every tab, each open as far as this person's
 * permissions reach. The editor itself is shared with the business's own
 * Edit order, see {@see OrderEditorDialog}.
 */
export default function AmendOrderDialog({
    orderId,
    revision,
    amend,
    open,
    onOpenChange,
}: {
    orderId: string;
    revision: OrderRevisionPanel;
    amend: OrderAmendPanel;
    /** When given, the page opens the editor too (from the customer card); otherwise it opens itself. */
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    return (
        <OrderEditorDialog
            // A saved change is a new version of the order: the editor starts again from it.
            key={revision.number}
            reference={amend.reference}
            details={revision}
            amend={amend}
            can={{
                edit_customer: revision.can.edit_customer,
                edit_address: revision.can.edit_address,
                revise_items: revision.can.revise_items === true,
                revise_prices: revision.can.revise_financials === true,
                edit_delivery: revision.can.revise_financials === true,
            }}
            urls={{
                save: OrderRevisionController.amend(orderId),
                preview: OrderRevisionController.preview(orderId),
                products: amend.products_url ?? null,
            }}
            staff
            open={open}
            onOpenChange={onOpenChange}
        />
    );
}
