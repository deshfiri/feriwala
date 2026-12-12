import InputError from '@/components/input-error';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { AttributeOption } from '@/types';

type Props = {
    attributes: AttributeOption[];
    picked: string[];
    onChange: (picked: string[]) => void;
    max: number;
    error?: string;
};

/**
 * The options a product that does not exist yet comes in (D66): tick sizes,
 * colours and the like, and the product's first save builds a variation for
 * every combination, through the same builder the saved product uses.
 *
 * The count is only what the ticks multiply to, shown so nobody saves 200
 * variations by accident; the server builds them and refuses more than its
 * limit.
 */
export default function NewProductVariants({
    attributes,
    picked,
    onChange,
    max,
    error,
}: Props) {
    const { t } = useTranslation();

    if (attributes.length === 0) {
        return (
            <p className="text-muted-foreground text-sm">
                {t('catalog.variants.new_none')}
            </p>
        );
    }

    const chosen = new Set(picked);
    const groups = attributes
        .map(
            (attribute) =>
                attribute.values.filter((value) => chosen.has(value.id)).length,
        )
        .filter((count) => count > 0);
    const combinations =
        groups.length === 0
            ? 0
            : groups.reduce((total, count) => total * count, 1);

    const toggle = (id: string) =>
        onChange(
            chosen.has(id)
                ? picked.filter((value) => value !== id)
                : [...picked, id],
        );

    return (
        <div className="space-y-5">
            {attributes.map((attribute) => (
                <fieldset key={attribute.id} className="space-y-2">
                    <legend className="text-sm font-medium">
                        {attribute.name}
                    </legend>
                    <div className="flex flex-wrap gap-2">
                        {attribute.values.map((value) => {
                            const on = chosen.has(value.id);

                            return (
                                <button
                                    key={value.id}
                                    type="button"
                                    aria-pressed={on}
                                    onClick={() => toggle(value.id)}
                                    className={cn(
                                        'focus-visible:ring-ring rounded-full border px-3 py-1 text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                        on
                                            ? 'bg-brand text-brand-foreground border-brand'
                                            : 'bg-background hover:bg-muted',
                                    )}
                                >
                                    {value.value}
                                </button>
                            );
                        })}
                    </div>
                </fieldset>
            ))}

            <p
                className={cn(
                    'text-sm',
                    combinations > max
                        ? 'text-destructive'
                        : 'text-muted-foreground',
                )}
                data-test="new-product-variant-count"
            >
                {combinations > max
                    ? t('catalog.variants.new_too_many', {
                          count: String(combinations),
                          max: String(max),
                      })
                    : t('catalog.variants.new_count', {
                          count: String(combinations),
                      })}
            </p>

            {error && <InputError message={error} />}
        </div>
    );
}
