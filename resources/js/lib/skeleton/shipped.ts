import { shipWith } from '@/lib/skeleton/memory';

/**
 * The traces every panel's screens ship with, one file a panel, each fetched
 * only by somebody in that panel and only once their page is done loading.
 * Written by `scripts/trace-skeletons.mjs`; never by hand.
 */
shipWith({
    admin: () => import('@/skeletons/panels/admin.json'),
    partner: () => import('@/skeletons/panels/partner.json'),
    vendor: () => import('@/skeletons/panels/vendor.json'),
});
