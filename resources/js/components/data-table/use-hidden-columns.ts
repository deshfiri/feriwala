import { useState } from 'react';
import type { Column } from '@/types';

/**
 * The columns someone hid on a table, kept for this tab: opening a row and
 * coming Back finds the table as it was left, not with every column out
 * again. One table is told from another on its page by its caption, or by
 * its columns where it has none.
 */
export function useHiddenColumns<T>(
    columns: Column<T>[],
    caption?: string,
): [Set<string>, (key: string) => void] {
    const storageKey =
        typeof window === 'undefined'
            ? null
            : `data-table-hidden:${window.location.pathname}:${
                  caption ?? columns.map((column) => column.key).join(',')
              }`;

    const [hidden, setHidden] = useState<Set<string>>(() => {
        const chosen = readHidden(storageKey);

        if (chosen === null) {
            return new Set(
                columns
                    .filter((column) => column.hiddenByDefault)
                    .map((column) => column.key),
            );
        }

        // Only what can still be hidden: a column since made permanent shows.
        return new Set(
            columns
                .filter(
                    (column) =>
                        !column.alwaysVisible && chosen.includes(column.key),
                )
                .map((column) => column.key),
        );
    });

    const toggle = (key: string) => {
        const next = new Set(hidden);

        if (next.has(key)) {
            next.delete(key);
        } else {
            next.add(key);
        }

        setHidden(next);

        if (storageKey !== null) {
            try {
                window.sessionStorage.setItem(
                    storageKey,
                    JSON.stringify([...next]),
                );
            } catch {
                // The choice still holds while the table is on screen.
            }
        }
    };

    return [hidden, toggle];
}

function readHidden(storageKey: string | null): string[] | null {
    if (storageKey === null) {
        return null;
    }

    try {
        const parsed: unknown = JSON.parse(
            window.sessionStorage.getItem(storageKey) ?? 'null',
        );

        return Array.isArray(parsed)
            ? parsed.filter((key): key is string => typeof key === 'string')
            : null;
    } catch {
        return null;
    }
}
