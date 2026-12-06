import type { StatusTone } from '@/lib/status';

/** What kind of account a request is about. */
export type DeletionKind = 'partner' | 'member' | 'platform_staff' | 'supplier';

/** One request in the staff queue (§5.3). */
export type DeletionQueueRow = {
    id: string;
    kind: DeletionKind;
    name: string | null;
    /** The person's email, or the Supplier's reference. */
    email: string | null;
    status: string;
    status_label: string;
    requested_at: string;
    waiting_days: number;
};

export type DeletionStatusTone = StatusTone;
