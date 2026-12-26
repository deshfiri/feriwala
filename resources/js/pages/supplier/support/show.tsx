import type { ComponentProps } from 'react';
import { SupportPathsProvider, vendorSupportPaths } from '@/lib/support-paths';
import SupportShow from '@/pages/support/show';
import { index } from '@/routes/supplier/support';

/**
 * A vendor's support tickets (D137): the partner's own screen, sending its
 * links and forms to the vendor panel.
 */
export default function VendorSupportShow(
    props: ComponentProps<typeof SupportShow>,
) {
    return (
        <SupportPathsProvider value={vendorSupportPaths}>
            <SupportShow {...props} />
        </SupportPathsProvider>
    );
}

VendorSupportShow.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
