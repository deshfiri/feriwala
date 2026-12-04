import { useState } from 'react';
import { xsrfToken } from '@/lib/xsrf';
import { labels as prepareLabels } from '@/routes/admin/orders/bulk';

export type LabelRefusal = { id: string; reference: string; reason: string };

/** What a print request came back with; `failed` when the server could not be asked. */
export type LabelPrintOutcome = {
    ready: number;
    refused: LabelRefusal[];
    printed: boolean;
    failed: boolean;
    blocked: boolean;
};

/**
 * Prints the shipping labels of one or more orders, the way the order list
 * and the quick view both do: the server issues any label still missing from
 * a booked parcel, says which orders have none and why, and the print page
 * opens for the rest — and the printing is noted on each order.
 *
 * The print window is opened on the click itself, so the browser lets it
 * open, and is pointed at the labels once they are ready.
 */
export function usePrintLabels() {
    const [preparing, setPreparing] = useState(false);

    const print = async (
        ids: string[],
        size: string,
    ): Promise<LabelPrintOutcome> => {
        const outcome: LabelPrintOutcome = {
            ready: 0,
            refused: [],
            printed: false,
            failed: false,
            blocked: false,
        };

        if (preparing || ids.length === 0) {
            return outcome;
        }

        const target = window.open('', '_blank');

        if (target === null) {
            return { ...outcome, blocked: true };
        }

        setPreparing(true);

        try {
            const response = await fetch(prepareLabels.url(), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ orders: ids, size }),
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as {
                ready: number;
                refused: LabelRefusal[];
                url: string | null;
            };

            if (answer.url) {
                target.location.href = `${answer.url}&autoprint=1`;
            } else {
                target.close();
            }

            return {
                ...outcome,
                ready: answer.ready,
                refused: answer.refused,
                printed: answer.url !== null,
            };
        } catch {
            target.close();

            return { ...outcome, failed: true };
        } finally {
            setPreparing(false);
        }
    };

    return { print, preparing };
}
