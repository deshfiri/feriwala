import { Link } from '@inertiajs/react';

/** A short list of names and figures, numbered when their order is the point. */
export default function SimpleList({
    rows,
    empty,
    ranked = false,
}: {
    rows: {
        key: string;
        primary: string;
        secondary?: string;
        value: string;
        extra?: string;
        href?: string;
        mono?: boolean;
    }[];
    empty: string;
    ranked?: boolean;
}) {
    if (rows.length === 0) {
        return <p className="text-muted-foreground text-sm">{empty}</p>;
    }

    const primaryClass = (row: { mono?: boolean }) =>
        row.mono ? 'font-mono text-sm font-medium' : 'font-medium';

    // One line each on a computer; on a phone, where half the row is the
    // figure, a long title wraps rather than losing its end.
    const lineClass =
        'block truncate max-sm:whitespace-normal max-sm:break-words';

    return (
        <ol className="divide-border divide-y text-sm">
            {rows.map((row, index) => (
                <li
                    key={row.key}
                    className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                >
                    <div className="flex min-w-0 flex-1 items-center gap-3">
                        {ranked && (
                            <span
                                aria-hidden="true"
                                className="bg-muted text-muted-foreground flex size-6 shrink-0 items-center justify-center rounded-md text-xs font-medium tabular-nums"
                            >
                                {index + 1}
                            </span>
                        )}
                        <div className="min-w-0 flex-1">
                            {row.href ? (
                                <Link
                                    href={row.href}
                                    className={`${primaryClass(row)} ${lineClass} underline-offset-4 hover:underline`}
                                >
                                    {row.primary}
                                </Link>
                            ) : (
                                <span
                                    className={`${primaryClass(row)} ${lineClass}`}
                                >
                                    {row.primary}
                                </span>
                            )}
                            {row.secondary && (
                                <div
                                    className={`text-muted-foreground text-xs ${lineClass}`}
                                >
                                    {row.secondary}
                                </div>
                            )}
                        </div>
                    </div>
                    <div className="shrink-0 text-right">
                        <div className="tabular font-semibold">{row.value}</div>
                        {row.extra && (
                            <div className="text-muted-foreground text-xs">
                                {row.extra}
                            </div>
                        )}
                    </div>
                </li>
            ))}
        </ol>
    );
}
