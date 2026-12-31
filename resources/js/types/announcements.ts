import type { StatusTone } from '@/lib/status';

/** Admin → Notifications has one list for partners and one for vendors. */
export type NotificationPanel = 'partners' | 'vendors';

export type NotificationChannel = 'email' | 'sms' | 'bell';

/** The language a notification is written and sent in. */
export type NotificationLanguage = 'en' | 'bn';

export type NotificationAudience =
    | 'all'
    | 'activated'
    | 'onboarding'
    | 'selected';

export type NotificationStatus =
    | 'draft'
    | 'scheduled'
    | 'sending'
    | 'sent'
    | 'archived';

/** An enum case as the server labels it, with the tone its pill wears. */
export type TaggedValue<T extends string = string> = {
    value: T;
    label: string;
    tone: StatusTone;
};

export type NotificationOption = { value: string; label: string };

/** A partner or vendor picked by hand. */
export type NotificationRecipient = {
    id: string;
    name: string;
    owner: string | null;
    email: string | null;
};

/** Per channel: how many sent, skipped, failed or still sending. */
export type NotificationResults = Partial<
    Record<
        NotificationChannel,
        Partial<Record<'sent' | 'skipped' | 'failed' | 'pending', number>>
    >
>;

export type NotificationRow = {
    id: string;
    kind: TaggedValue;
    status: TaggedValue<NotificationStatus>;
    locale: { value: NotificationLanguage; label: string };
    editable: boolean;
    archivable: boolean;
    subject: string | null;
    preview: string | null;
    channels: NotificationChannel[];
    audience: NotificationAudience;
    recipients: number;
    scheduled_at: string | null;
    sent_at: string | null;
    archived_at: string | null;
    updated_at: string | null;
    created_by: string | null;
    updated_by: string | null;
    results: NotificationResults;
};
