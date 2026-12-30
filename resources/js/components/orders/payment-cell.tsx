import { Banknote, CreditCard, Store, Wallet } from '@/components/icons';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

/** How each order is paid: cash at the door, online, the Partner's own gateway, or the wallet. */
const METHOD_ICONS: Record<string, typeof CreditCard> = {
    cod: Banknote,
    online: CreditCard,
    partner_gateway: Store,
    wallet: Wallet,
};

/**
 * An order's payment in a list: where the payment stands as a coloured pill,
 * and how it is paid beneath it, the same on every order list in Banij.
 */
export default function PaymentCell({
    label,
    tone,
    method = null,
}: {
    label: string;
    tone: StatusTone;
    /** `cod`, `online`, `partner_gateway` or `wallet`; null shows no method. */
    method?: string | null;
}) {
    const { t } = useTranslation();
    const Icon = method ? (METHOD_ICONS[method] ?? CreditCard) : null;

    return (
        <div
            className="flex min-w-0 flex-col items-start gap-1"
            data-test="order-payment"
        >
            <StatusPill tone={tone} label={label} />
            {method && Icon && (
                <span className="text-muted-foreground inline-flex items-center gap-1 text-xs whitespace-nowrap">
                    <Icon className="size-3.5" aria-hidden="true" />
                    {t(`orders.admin.payment_methods.${method}`)}
                </span>
            )}
        </div>
    );
}
