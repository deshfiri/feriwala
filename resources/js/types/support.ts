import type { StatusTone } from '@/lib/status';

export type SupportOption = {
    value: string;
    label: string;
    note?: string | null;
    email?: string;
    /** Agents: open tickets they hold, whether they answer tickets, whether they are away. */
    load?: number;
    answers?: boolean;
    away?: boolean;
    /** Automatic assignment can give them a ticket: a department member or Customer Support. */
    pool?: boolean;
};

export type SupportTicketRow = {
    id: string;
    reference: string;
    subject: string;
    category: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    assignee: string | null;
    created_at: string;
    last_activity_at: string;
    unread: boolean;
    /** The newest message the reader may see, run together on one line; null before any. */
    preview?: string | null;
    preview_from?: 'partner' | 'vendor' | 'staff' | null;
    /** Staff only: the newest message is an internal note. */
    preview_internal?: boolean;
    partner?: string;
    /** Whose ticket it is, for the staff queue (D137). */
    customer_kind?: 'partner' | 'vendor';
    department?: string | null;
    priority?: string;
    priority_label?: string;
    priority_tone?: StatusTone;
    /** Since when the partner has waited for Banij's reply (staff list only). */
    waiting_since?: string | null;
};

export type SupportAttachment = {
    id: string;
    name: string;
    mime_type: string;
    size_bytes: number;
    url: string;
};

export type SupportMessage = {
    id: string;
    author: string;
    from: 'partner' | 'vendor' | 'staff';
    internal: boolean;
    body: string;
    created_at: string;
    /** When its agent last changed its words; null when never. */
    edited_at?: string | null;
    /** Staff only: the reader wrote it, so may change its words. */
    can_edit?: boolean;
    attachments: SupportAttachment[];
};

export type SupportHistoryEntry = {
    type: 'status' | 'assigned' | 'transferred' | 'priority';
    from: string | null;
    to: string | null;
    reason: string | null;
    actor: string | null;
    at: string;
};

export type SupportTicketSummary = {
    id: string;
    reference: string;
    subject: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    category: string;
    website: string | null;
    related: { kind: string; label: string | null } | null;
    assignee: string | null;
    resolution_summary: string | null;
    resolved_at: string | null;
    closed_at: string | null;
    created_at: string;
};

export type SupportLimits = { max_files: number; accept: string };
