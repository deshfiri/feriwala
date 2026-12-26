import type { ComponentProps } from 'react';
import { SupportPathsProvider, vendorSupportPaths } from '@/lib/support-paths';
import SupportIndex from '@/pages/support/index';
import { index } from '@/routes/supplier/support';

/**
 * A vendor's support tickets (D137): the partner's own screen, sending its
 * links and forms to the vendor panel.
 */
export default function VendorSupportIndex(
    props: ComponentProps<typeof SupportIndex>,
) {
    return (
        <SupportPathsProvider value={vendorSupportPaths}>
            <SupportIndex {...props} />
        </SupportPathsProvider>
    );
}

VendorSupportIndex.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
