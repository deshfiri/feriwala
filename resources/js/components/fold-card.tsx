import type { ReactNode } from 'react';
import { ChevronDown } from '@/components/icons';

/**
 * A titled panel that opens when asked: for what most people never need to
 * read, so the page stays short for everyone else. Looks like a SectionCard,
 * 16px edges on a phone included.
 */
export default function FoldCard({
    title,
    description,
    badge,
    open = false,
    children,
}: {
    title: string;
    description?: string;
    /** A short state shown beside the title, open or closed. */
    badge?: ReactNode;
    open?: boolean;
    children: ReactNode;
}) {
    return (
        <details
            open={open}
            className="bg-card group/fold rounded-xl border shadow-sm"
        >
            <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-xl px-4 py-3 sm:px-5 [&::-webkit-details-marker]:hidden">
                <div className="min-w-0 flex-1 space-y-0.5">
                    <h2 className="text-base leading-6 font-semibold tracking-tight">
                        {title}
                    </h2>
                    {description && (
                        <p className="text-muted-foreground text-sm text-pretty">
                            {description}
                        </p>
                    )}
                </div>
                {badge}
                <ChevronDown
                    aria-hidden="true"
                    className="text-muted-foreground size-5 shrink-0 transition-transform group-open/fold:rotate-180"
                />
            </summary>
            <div className="border-t px-4 py-4 sm:px-5 sm:py-5">{children}</div>
        </details>
    );
}
