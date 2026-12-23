import type { ComponentProps } from 'react';
import LearningVideo from '@/pages/learning/show';
import { index } from '@/routes/supplier/learning';

/** One learning video in the vendor panel (D112), as partners watch theirs. */
export default function SupplierLearningVideo(
    props: ComponentProps<typeof LearningVideo>,
) {
    return <LearningVideo {...props} />;
}

SupplierLearningVideo.layout = {
    breadcrumbs: [{ title: 'supplier.nav.learning', href: index() }],
};
