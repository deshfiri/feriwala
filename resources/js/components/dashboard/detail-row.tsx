import type { ReactNode } from 'react';

/**
 * The row of what a period is made of: three panels side by side, and where only
 * two fit, the third takes the row beneath rather than half of it.
 */
export default function DetailRow({ children }: { children: ReactNode }) {
    return (
        <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-2 xl:grid-cols-3 lg:max-xl:[&>:last-child:nth-child(odd)]:col-span-2">
            {children}
        </div>
    );
}
