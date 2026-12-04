import { useEffect } from 'react';
import { toast } from 'sonner';

/** When each set of errors was last shown, so a re-render never repeats it. */
const shown = new Map<string, number>();

/**
 * A set of errors, shown as one notification rather than as a box in the
 * page (Banij's rule: errors appear in one place): the title, then each
 * reason. Kept in the page for screen readers only.
 */
export default function AlertError({
    errors,
    title,
}: {
    errors: string[];
    title?: string;
}) {
    const unique = Array.from(new Set(errors));
    const heading = title || 'Something went wrong.';
    const key = `${heading}\n${unique.join('\n')}`;

    useEffect(() => {
        const now = Date.now();

        if (unique.length === 0 || now - (shown.get(key) ?? 0) < 2000) {
            return;
        }

        shown.set(key, now);
        toast.error(heading, {
            description: (
                <ul className="list-inside list-disc space-y-0.5">
                    {unique.slice(0, 5).map((error, index) => (
                        <li key={index}>{error}</li>
                    ))}
                    {unique.length > 5 && <li>+{unique.length - 5}</li>}
                </ul>
            ),
            duration: 8000,
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    return (
        <div className="sr-only" role="status">
            {heading}: {unique.join('; ')}
        </div>
    );
}
