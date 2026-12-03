import type { AddressPlace } from '@/components/address-book/area-picker';

export type AddressLocationSnapshot = {
    division: { en: string; bn: string } | null;
    district: { en: string; bn: string } | null;
    upazila: { en: string; bn: string } | null;
    union: { en: string; bn: string } | null;
    area?: { en: string; bn: string } | null;
};

export type AddressRow = {
    id: string;
    type: string;
    is_active: boolean;
    is_default: boolean;
    contact_name: string;
    contact_mobile: string;
    detailed_address: string;
    landmark: string | null;
    postcode: string | null;
    location_snapshot: AddressLocationSnapshot;
    location: AddressPlace;
};

/** What a `<Form>` needs to submit — the shape Wayfinder's `.form()` returns. */
export type AddressFormAction = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};
