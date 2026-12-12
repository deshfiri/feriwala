import { cn } from '@/lib/utils';

/**
 * A product's tile on an order or checkout line.
 *
 * The product's photo when the line has one, contained in its frame; otherwise
 * the product's first letter on the surface tone (order lines record what was
 * bought as text). Decoration only and hidden from assistive technology; the
 * name sits beside it.
 */
export default function LineThumb({
    name,
    quantity,
    image,
    className,
}: {
    name: string;
    quantity?: number;
    image?: string | null;
    className?: string;
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'bg-muted text-muted-foreground relative flex size-12 shrink-0 items-center justify-center rounded-lg border text-base font-semibold uppercase',
                className,
            )}
        >
            {image ? (
                <img
                    src={image}
                    alt=""
                    loading="lazy"
                    className="bg-background size-full rounded-[inherit] object-contain"
                />
            ) : (
                name.trim().charAt(0) || '·'
            )}
            {quantity !== undefined && (
                <span className="bg-primary text-primary-foreground absolute -top-1.5 -right-1.5 flex min-w-5 items-center justify-center rounded-full px-1 text-[11px] leading-5 font-medium tabular-nums">
                    {quantity}
                </span>
            )}
        </span>
    );
}
