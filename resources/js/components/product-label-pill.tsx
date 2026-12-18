import { cn } from '@/lib/utils';

/** A product label as the partner set it up (D52). */
export type ProductLabel = {
    id: string;
    /** A built-in label's key; null for one the partner made. */
    key: string | null;
    name: string;
    background: string;
    color: string;
    built_in: boolean;
    products_count: number;
};

/**
 * A label drawn the way the storefront draws it on a product card: the
 * partner's own colours, which are content rather than palette, so the only
 * place a colour goes straight into a component. The name is always written
 * out, so it never relies on the colour alone (§33.9).
 */
export default function ProductLabelPill({
    name,
    background,
    color,
    className,
}: {
    name: string;
    background: string;
    color: string;
    className?: string;
}) {
    return (
        <span
            className={cn(
                // Banij's badge shape (owner, 2026-12-19): the status pills' corners and border.
                'inline-flex max-w-40 items-center truncate rounded-md border border-black/10 px-2 py-0.5 text-xs font-medium',
                className,
            )}
            style={{ backgroundColor: background, color }}
        >
            {name}
        </span>
    );
}
