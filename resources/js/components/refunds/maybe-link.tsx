import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

/** A link where the reader may go there, and plain words where they may not. */
export default function MaybeLink({
    href,
    children,
}: {
    href: string | null;
    children: ReactNode;
}) {
    return href === null ? (
        children
    ) : (
        <Link href={href} className="underline-offset-4 hover:underline">
            {children}
        </Link>
    );
}
