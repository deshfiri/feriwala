import type { ComponentProps } from 'react';
import { SupportPathsProvider, vendorSupportPaths } from '@/lib/support-paths';
import SupportCreate from '@/pages/support/create';
import { index } from '@/routes/supplier/support';

/**
 * A vendor's support tickets (D137): the partner's own screen, sending its
 * links and forms to the vendor panel.
 */
export default function VendorSupportCreate(
    props: ComponentProps<typeof SupportCreate>,
) {
    return (
        <SupportPathsProvider value={vendorSupportPaths}>
            <SupportCreate {...props} />
        </SupportPathsProvider>
    );
}

VendorSupportCreate.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
