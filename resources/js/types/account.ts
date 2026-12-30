/**
 * The one business account the signed-in person works in (D1).
 *
 * Singular, and there is no list beside it. The starter kit shared `currentTeam`
 * plus `teams` so the shell could offer a switcher; a person here belongs to one
 * account and cannot switch, so shipping a list would only invite a control that
 * has nothing to control.
 *
 * `managesStaff` and `allowsStaff` are separate answers to separate questions:
 * whether this person may manage staff, and whether the package has any staff
 * facility at all. Either being false hides the Staff area outright rather than
 * showing it disabled.
 */
export interface AccountContext {
    id: string;
    name: string;
    status: string;
    role: 'owner' | 'manager' | 'staff';
    roleLabel: string;
    isOwner: boolean;
    managesStaff: boolean;
    allowsStaff: boolean;
    /** Trading, on a package that includes wholesale purchasing (§10.2). */
    allowsWholesale: boolean;
    /** Trading, on a package that includes Partner Selling (§10.1). */
    allowsPartnerSelling: boolean;
    /** Central stock is set aside for this account right now (§19, P3-30). */
    holdsAllocatedStock: boolean;
    /** Products in this person's wholesale cart (§14, P4-4). */
    wholesaleCartLines: number;
    /** The account has wholesale orders to follow (§10.2, P4-12). */
    hasWholesaleOrders: boolean;
    /** Trading, on a package that includes a dedicated website (§16, P5-8). */
    allowsWebsites: boolean;
    /** The account has a website that is not closed (§16.4). */
    hasWebsites: boolean;
    /** Sells to customers; false for one that only buys at wholesale. */
    sellsToCustomers?: boolean;
    /** Whether the package includes the Content Library (D136). */
    allowsContentLibrary?: boolean;
    /** The business's own referrals and earnings (D24). */
    viewsReferrals: boolean;
    /** May run the business's external store connections (D29). */
    managesStores: boolean;
    /** May read the business's orders and customers from every source (D29). */
    viewsOrders: boolean;
    /** May open and follow the business's support tickets with Banij. */
    managesSupport: boolean;
    /** The business's logo, or null for the plain building mark. */
    logoUrl: string | null;
    /** May change the business itself: its logo, its details. */
    editsBusiness: boolean;
    /**
     * The business is activated. Until it is, the sidebar shows only setting
     * up, the package and invoices, support and settings (D109).
     */
    isActivated?: boolean;
    /** Features staff have restricted, and when each ends (D137). */
    restrictions?: Array<{ feature: string; ends_at: string | null }>;
}

export interface StaffMember {
    id: string;
    name: string;
    email: string;
    role: string;
    roleLabel: string;
    isOwner: boolean;
    isYou: boolean;
    canManage: boolean;
    joinedAt: string | null;
}

export interface StaffInvitation {
    id: string;
    email: string;
    role: string;
    roleLabel: string;
    invitedBy: string | null;
    expiresAt: string;
}

export interface StaffAllowance {
    /** null means the package sets no cap. */
    limit: number | null;
    used: number;
    remaining: number | null;
}
