import { toast } from 'sonner';
import type { FlashToast } from '@/types/ui';

/** How many details one notification lists; the rest are counted. */
const LISTED = 5;

/** Long enough to read a list, which can also be closed sooner by its button. */
const LIST_MS = 15000;

/**
 * One notification. Its details, when it has any, are listed under the title:
 * the orders a bulk action left alone and why, the fields a form refused.
 */
export function showToast({ type, message, details = [] }: FlashToast): void {
    const unique = Array.from(new Set(details));

    if (unique.length === 0) {
        toast[type](message);

        return;
    }

    toast[type](message, {
        description: (
            <ul className="list-disc space-y-0.5 ps-4">
                {unique.slice(0, LISTED).map((detail) => (
                    <li key={detail}>{detail}</li>
                ))}
                {unique.length > LISTED && (
                    <li>+{String(unique.length - LISTED)}</li>
                )}
            </ul>
        ),
        duration: LIST_MS,
        closeButton: true,
        classNames: {
            // After the words, level with the title.
            closeButton:
                'order-last -mt-1 -mr-1 flex size-8 shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-foreground/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none [&>svg]:size-4',
        },
    });
}
