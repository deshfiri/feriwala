<?php

namespace App\Domain\Account\Enums;

use App\Domain\Access\PermissionCatalogue;

/**
 * What a person may do inside their own business account (§8.1, §32).
 *
 * Distinct from {@see PermissionCatalogue}, which is the
 * platform-wide catalogue Banij's own staff hold roles in. This one never
 * leaves the account: holding `staff:invite` here says nothing about any other
 * business, and everything is resolved through `business_account_members`.
 *
 * The vocabulary is Account, Staff and Permissions. There is no team.
 */
enum AccountPermission: string
{
    /** Rename the business, change its settings. */
    case UpdateAccount = 'account:update';

    case InviteStaff = 'staff:invite';
    case UpdateStaff = 'staff:update';
    case RemoveStaff = 'staff:remove';

    case RevokeInvitation = 'invitation:revoke';

    /**
     * The business's own referral code, direct referrals and earnings (D24).
     *
     * The owner's by default: earnings are the business's money, and who it
     * referred is the owner's relationship.
     */
    case ViewReferrals = 'referral:view';

    /**
     * Connect, change and disconnect the business's own external stores (D29).
     *
     * The owner's by default: a connection holds the keys to somebody's shop.
     */
    case ManageStores = 'store:manage';

    /**
     * Read the business's orders and customers, from every source (D29).
     */
    case ViewOrders = 'order:view';

    /**
     * Open, follow, reply to, close and reopen the business's support tickets
     * with Banij. The owner's and a manager's by default.
     */
    case ManageSupport = 'support:manage';
}
