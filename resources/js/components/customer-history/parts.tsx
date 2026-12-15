import type { ReactNode } from 'react';

/** One titled part of the drawer. */
export function Section({
    title,
    actions,
    children,
}: {
    title: string;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="space-y-3 p-4">
            <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                <h3 className="text-sm font-semibold">{title}</h3>
                {actions}
            </div>
            {children}
        </section>
    );
}

/**
 * A small grid of figures. What is not known is a dash, never a zero. Two to
 * a row on a phone, where a drawer is too narrow for three whole labels.
 */
export function Figures({
    items,
}: {
    items: [label: string, value: string | number | null][];
}) {
    return (
        <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3">
            {items.map(([label, value]) => (
                <div key={label} className="rounded-md border px-2.5 py-2">
                    <dt className="text-muted-foreground truncate text-xs">
                        {label}
                    </dt>
                    <dd className="text-base font-semibold tabular-nums">
                        {value ?? '—'}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
