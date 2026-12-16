import { Building2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { SidebarMenuButton } from '@/components/ui/sidebar';
import { useWorkingAccount } from '@/hooks/use-working-account';

/**
 * The card at the head of the rail and the slide-out menu that names the
 * account being worked in, the same in every panel (2026-12-15): the
 * business's mark on a light tile, its name, and a second line saying more
 * (the person's role in a Partner business, a vendor's reference).
 *
 * It is a label, not a control: there is nowhere for it to go, so it is not a
 * button, takes no place in the tab order, and is not what the slide-out
 * menu focuses as it opens. Collapsed to icons, the name fades as the card
 * narrows to its mark, and is in the rail's tooltip. On a phone the rail is a
 * drawer at full width, so the name always shows there whatever the desktop
 * rail was left as.
 */
export function AccountCard({
    name,
    detail,
    mark,
}: {
    name: string;
    detail?: string | null;
    /** The business's logo, or an icon standing in for it. */
    mark: ReactNode;
}) {
    return (
        <SidebarMenuButton
            asChild
            tooltip={{ children: name }}
            className="bg-card hover:bg-card active:bg-card h-12 cursor-default gap-2.5 rounded-lg border px-2 py-1.5 shadow-xs transition-[height,padding,border-width,border-radius,background-color,box-shadow] duration-200 ease-linear group-data-[collapsible=icon]:size-8! group-data-[collapsible=icon]:rounded-md group-data-[collapsible=icon]:border-0 group-data-[collapsible=icon]:bg-transparent group-data-[collapsible=icon]:p-0! group-data-[collapsible=icon]:shadow-none group-data-[collapsible=icon]:transition-[width,height,padding,border-width,border-radius,background-color,box-shadow]"
        >
            <div>
                <div className="bg-background flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-md border">
                    {mark}
                </div>
                <div className="grid min-w-0 flex-1 text-left leading-tight transition-opacity duration-200 ease-linear group-data-[collapsible=icon]:opacity-0 group-data-[collapsible=icon]:duration-100">
                    <span className="text-foreground truncate text-sm font-semibold tracking-tight group-data-[collapsible=icon]:text-clip!">
                        {name}
                    </span>
                    {detail ? (
                        <span className="text-muted-foreground truncate text-xs group-data-[collapsible=icon]:text-clip!">
                            {detail}
                        </span>
                    ) : null}
                </div>
            </div>
        </SidebarMenuButton>
    );
}

/**
 * Names the Partner business being worked in, and this person's role in it.
 *
 * This replaces the starter kit's team switcher. A person belongs to one
 * business account and cannot switch, so a dropdown here would open onto a list
 * of one and imply a choice that does not exist (D1). What is still worth
 * showing is *which* account — an invited staff member wants to see whose
 * business they are inside, and their own role in it.
 *
 * Nothing renders for platform staff, who have no account at all.
 */
export function AccountBadge({ inHeader = false }: { inHeader?: boolean }) {
    const account = useWorkingAccount();

    if (!account) {
        return null;
    }

    if (inHeader) {
        return (
            <div className="flex items-center gap-2 text-sm">
                {account.logoUrl ? (
                    <img
                        src={account.logoUrl}
                        alt={account.name}
                        className="size-5 shrink-0 rounded object-contain"
                    />
                ) : (
                    <Building2 className="text-muted-foreground size-4 shrink-0" />
                )}
                <span className="truncate font-medium">{account.name}</span>
            </div>
        );
    }

    return (
        <AccountCard
            name={account.name}
            detail={account.roleLabel}
            mark={
                /*
                 * The business's logo when it has one, shown whole (most are
                 * wider than tall), never cropped; the plain building mark
                 * when not.
                 */
                account.logoUrl ? (
                    <img
                        src={account.logoUrl}
                        alt={account.name}
                        className="size-full object-contain p-0.5"
                    />
                ) : (
                    <Building2
                        aria-hidden="true"
                        className="text-brand size-4"
                    />
                )
            }
        />
    );
}
