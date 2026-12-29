import RestrictedAccount, {
    type RestrictedAccountProps,
} from '@/components/restrictions/restricted-account';
import { index as tickets } from '@/routes/support';

/** All a suspended or closed partner sees of their panel (D147, D148). */
export default function AccountRestricted(props: RestrictedAccountProps) {
    return <RestrictedAccount {...props} tickets={tickets()} />;
}
