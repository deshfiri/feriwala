import type { Translate } from '@/hooks/use-translation';

/**
 * What an empty box of an order's customer or address says: the same detail is
 * kept under several names (`name`, `contact_name`), and each gets one example.
 */
export function orderFieldExample(field: string, t: Translate): string {
    switch (field) {
        case 'name':
        case 'contact_name':
            return t('placeholder.person');
        case 'business_name':
            return t('placeholder.business');
        case 'mobile':
        case 'phone':
        case 'contact_mobile':
            return '01XXXXXXXXX';
        case 'email':
            return 'email@example.com';
        case 'postcode':
            return '1216';
        case 'landmark':
            return t('placeholder.landmark');
        case 'area':
        case 'union':
        case 'upazila':
            return t('placeholder.area');
        case 'city':
        case 'district':
        case 'division':
            return t('placeholder.district');
        case 'customer_note':
            return t('placeholder.customer_note');
        default:
            return t('address.banij.detailed_placeholder');
    }
}
