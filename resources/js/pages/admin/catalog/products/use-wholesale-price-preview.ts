import ProductController from '@/actions/App/Http/Controllers/Admin/ProductController';
import useServerPreview from '@/hooks/use-server-preview';
import type { Money } from '@/lib/money';

export type WholesalePricePreview = {
    base_cost: Money;
    wholesale_price: Money;
    /** The percentage as the server normalised it, e.g. "12.5". */
    markup_percentage: string;
};

/**
 * The wholesale price a base cost and markup give, asked of the server (D26).
 * Null while `enabled` is false or an input is blank.
 */
export default function useWholesalePricePreview(
    enabled: boolean,
    baseCost: string,
    markup: string,
) {
    return useServerPreview<WholesalePricePreview>(
        ProductController.pricePreview.url(),
        !enabled || baseCost.trim() === '' || markup.trim() === ''
            ? null
            : {
                  base_cost: baseCost.trim(),
                  wholesale_markup_percentage: markup.trim(),
              },
    );
}
