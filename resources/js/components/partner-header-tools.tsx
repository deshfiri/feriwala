import { Link } from '@inertiajs/react';
import { ShoppingCart } from 'lucide-react';
import {
    headerBadge,
    headerIcon,
    headerIconControl,
} from '@/components/header/header-bar';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/hooks/use-translation';
import BalancePill from '@/components/wallet/balance-pill';
import { useWorkingAccount } from '@/hooks/use-working-account';
import { cn } from '@/lib/utils';
import { show as cartShow } from '@/routes/wholesale/cart';
import { quickView, show as walletShow } from '@/routes/wallet';

/**
 * The Partner's two header shortcuts: the wholesale cart, and a quick look at
 * the wallet balance. Neither is drawn for anyone the server did not give an
 * account to, and each only where that facility is real for the account.
 */
export default function PartnerHeaderTools() {
    const account = useWorkingAccount();

    if (!account) {
        return null;
    }

    return (
        /*
         * Below `md` the bar keeps only the cart (mobile redesign,
         * 2026-12-15); the wallet is a step away in the menu, under Finance.
         * With no cart there is nothing here then, so no gap is left for it
         * either.
         */
        <div
            className={cn(
                // The bar's one 4px step between controls, at every width.
                'flex items-center gap-1',
                !account.allowsWholesale && 'hidden md:flex',
            )}
        >
            {account.status === 'active' && (
                <BalancePill
                    url={quickView.url()}
                    details={walletShow()}
                    // Only where the bar has room for its words (owner,
                    // 2026-12-18), white as before on the brand's bar.
                    className="banij-bar-plain hidden xl:block"
                />
            )}
            {account.allowsWholesale && <CartShortcut />}
        </div>
    );
}

/**
 * The cart's count comes from the server with every page (`wholesaleCartLines`);
 * nothing here counts anything.
 */
function CartShortcut() {
    const { t } = useTranslation();
    const account = useWorkingAccount();
    const lines = account?.wholesaleCartLines ?? 0;
    const label =
        lines > 0
            ? t('header.cart.with_items', { count: lines })
            : t('header.cart.empty');

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    asChild
                    variant="ghost"
                    size="icon"
                    className={cn(headerIconControl, 'relative')}
                >
                    <Link
                        href={cartShow()}
                        aria-label={label}
                        data-test="header-cart"
                    >
                        <ShoppingCart
                            className={headerIcon}
                            aria-hidden="true"
                        />
                        {lines > 0 && (
                            <span
                                aria-hidden="true"
                                data-test="header-cart-count"
                                className={headerBadge}
                            >
                                {lines > 99 ? '99+' : lines}
                            </span>
                        )}
                    </Link>
                </Button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
