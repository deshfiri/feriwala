import type { ComponentProps } from 'react';
import LearningCenter from '@/pages/learning/index';
import { index } from '@/routes/supplier/learning';

/**
 * The vendor panel's Learning Center (D112): the same page partners have,
 * showing the videos meant for vendors, in the vendor layout.
 */
export default function SupplierLearningCenter(
    props: ComponentProps<typeof LearningCenter>,
) {
    return <LearningCenter {...props} />;
}

SupplierLearningCenter.layout = {
    breadcrumbs: [{ title: 'supplier.nav.learning', href: index() }],
};
