import RestrictedAccount, {
    type RestrictedAccountProps,
} from '@/components/restrictions/restricted-account';
import { index as tickets } from '@/routes/supplier/support';

/** All a suspended or closed vendor sees of their panel (D147, D148). */
export default function SupplierAccountRestricted(
    props: RestrictedAccountProps,
) {
    return <RestrictedAccount {...props} tickets={tickets()} />;
}
