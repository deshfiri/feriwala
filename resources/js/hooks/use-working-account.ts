import { usePage } from '@inertiajs/react';
import type { AccountContext } from '@/types';

/**
 * Whether an `account` prop is the one every page shares (`AccountContext`,
 * the business the signed-in person works in) and not a page's own. Only the
 * shared one carries what the person may do in it.
 */
function isWorkingAccount(value: unknown): value is AccountContext {
    return (
        typeof value === 'object' &&
        value !== null &&
        ('managesStaff' in value || 'allowsWholesale' in value)
    );
}

/**
 * The business account the signed-in person works in (D1), for the shell: the
 * rail's card and navigation, the bar's wallet and cart. Null for an
 * administrator, who works in none.
 *
 * Read through here rather than as `usePage().props.account`, because a page's
 * own prop of that name replaces the shared one while the page is open. The
 * admin activation review and withdrawal limits hand themselves an `account`
 * of their own, and the shell read it as the administrator's: the admin panel
 * took on that Partner's card, menus and wallet for as long as the page was
 * open (found and fixed in the polish of 2026-12-15).
 */
export function useWorkingAccount(): AccountContext | null {
    const { account } = usePage<{ account?: unknown }>().props;

    return isWorkingAccount(account) ? account : null;
}

/**
 * The business whose menu the shell draws. Null for Banij's own staff who also
 * own a suspended or closed one (D147, D148): they have only the admin panel's
 * menu. Anybody else's shell is marked `panelRestriction` by the server, and
 * keeps the business with the menu of an account still being set up.
 */
export function usePanelAccount(): AccountContext | null {
    const account = useWorkingAccount();
    const { panelRestriction } = usePage().props;
    const shut =
        account?.status === 'suspended' || account?.status === 'closed';

    return shut && !panelRestriction ? null : account;
}
