import { Store } from '@/components/icons';
import { AccountCard } from '@/components/account-badge';

type SupplierAccount = {
    business_name: string;
    reference: string;
};

/**
 * Names the vendor account being worked in and its reference — the same card
 * a Partner business has at the head of its rail ({@see AccountCard}), with
 * the shop mark standing in for a logo. A label, not a control: there is
 * nowhere to switch to, as one vendor login is one vendor account (D25).
 */
export function SupplierAccountBadge({
    account,
}: {
    account: SupplierAccount | null;
}) {
    if (!account) {
        return null;
    }

    return (
        <AccountCard
            name={account.business_name}
            detail={account.reference}
            mark={<Store aria-hidden="true" className="text-brand size-4" />}
        />
    );
}
