import { createContext, useContext } from 'react';
import PartnerSupportTicketController from '@/actions/App/Http/Controllers/Erp/SupportTicketController';
import VendorSupportTicketController from '@/actions/App/Http/Controllers/Supplier/SupportTicketController';
import * as partnerRoutes from '@/routes/support';
import * as vendorRoutes from '@/routes/supplier/support';

/**
 * Where a support ticket screen sends its links and forms (D137): the
 * partner panel's addresses, or the vendor panel's for the same screens.
 * The partner pages read them from here, so a vendor's ticket pages are the
 * very same screens, not copies that drift apart.
 */
export type SupportPaths = {
    /** Whose screens these are: which messages are "you". */
    viewer: 'partner' | 'vendor';
    index: typeof partnerRoutes.index;
    create: typeof partnerRoutes.create;
    show: typeof partnerRoutes.show;
    store: typeof PartnerSupportTicketController.store.form;
    reply: typeof PartnerSupportTicketController.reply.form;
    close: typeof PartnerSupportTicketController.close.form;
    reopen: typeof PartnerSupportTicketController.reopen.form;
    rate: typeof PartnerSupportTicketController.rate.form;
};

export const partnerSupportPaths: SupportPaths = {
    viewer: 'partner',
    index: partnerRoutes.index,
    create: partnerRoutes.create,
    show: partnerRoutes.show,
    store: PartnerSupportTicketController.store.form,
    reply: PartnerSupportTicketController.reply.form,
    close: PartnerSupportTicketController.close.form,
    reopen: PartnerSupportTicketController.reopen.form,
    rate: PartnerSupportTicketController.rate.form,
};

export const vendorSupportPaths: SupportPaths = {
    viewer: 'vendor',
    index: vendorRoutes.index,
    create: vendorRoutes.create,
    show: vendorRoutes.show,
    store: VendorSupportTicketController.store.form,
    reply: VendorSupportTicketController.reply.form,
    close: VendorSupportTicketController.close.form,
    reopen: VendorSupportTicketController.reopen.form,
    rate: VendorSupportTicketController.rate.form,
};

const SupportPathsContext = createContext<SupportPaths>(partnerSupportPaths);

export const SupportPathsProvider = SupportPathsContext.Provider;

export function useSupportPaths(): SupportPaths {
    return useContext(SupportPathsContext);
}
