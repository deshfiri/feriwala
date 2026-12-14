import { usePage } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { SidebarMenuButton, useSidebar } from '@/components/ui/sidebar';

/**
 * Names the account being worked in. It is a label, not a control.
 *
 * This replaces the starter kit's team switcher. A person belongs to one
 * business account and cannot switch, so a dropdown here would open onto a list
 * of one and imply a choice that does not exist (D1). What is still worth
 * showing is *which* account — an invited staff member wants to see whose
 * business they are inside, and their own role in it.
 *
 * Collapsed to icons, the name moves into the rail's tooltip rather than
 * disappearing. On a phone the rail is a drawer at full width, so the name
 * always shows there whatever the desktop rail was left as.
 *
 * Nothing renders for platform staff, who have no account at all.
 */
export function AccountBadge({ inHeader = false }: { inHeader?: boolean }) {
    const { account } = usePage().props;
    const { state, isMobile } = useSidebar();

    if (!account) {
        return null;
    }

    if (inHeader) {
        return (
            <div className="flex items-center gap-2 text-sm">
                <BusinessMark
                    logoUrl={account.logoUrl}
                    name={account.name}
                    small
                />
                <span className="truncate font-medium">{account.name}</span>
            </div>
        );
    }

    return (
        <SidebarMenuButton
            tooltip={{ children: account.name }}
            // Not a button in behaviour: there is nowhere for it to go.
            className="bg-card hover:bg-card active:bg-card h-11 cursor-default gap-2.5 rounded-lg border px-1.5 shadow-xs group-data-[collapsible=icon]:size-8! group-data-[collapsible=icon]:rounded-md group-data-[collapsible=icon]:border-0 group-data-[collapsible=icon]:bg-transparent group-data-[collapsible=icon]:p-0! group-data-[collapsible=icon]:shadow-none"
        >
            <BusinessMark logoUrl={account.logoUrl} name={account.name} />
            {state === 'expanded' || isMobile ? (
                <span className="text-foreground min-w-0 flex-1 truncate text-left text-sm font-semibold tracking-tight">
                    {account.name}
                </span>
            ) : null}
        </SidebarMenuButton>
    );
}

/**
 * The business's logo when it has one, the plain building mark when not. A
 * logo is shown whole on a light tile (most are wider than tall), never cropped.
 */
function BusinessMark({
    logoUrl,
    name,
    small = false,
}: {
    logoUrl: string | null;
    name: string;
    small?: boolean;
}) {
    if (small) {
        return logoUrl ? (
            <img
                src={logoUrl}
                alt={name}
                className="size-5 shrink-0 rounded object-contain"
            />
        ) : (
            <Building2 className="text-muted-foreground size-4 shrink-0" />
        );
    }

    return (
        <div className="bg-background flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-md border">
            {logoUrl ? (
                <img
                    src={logoUrl}
                    alt={name}
                    className="size-full object-contain p-0.5"
                />
            ) : (
                <Building2 aria-hidden="true" className="text-brand size-4" />
            )}
        </div>
    );
}
