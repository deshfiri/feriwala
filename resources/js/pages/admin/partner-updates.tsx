import { Head, useForm } from '@inertiajs/react';
import { Megaphone, Send, X } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import RichTextEditor from '@/components/forms/rich-text-editor';
import Textarea from '@/components/forms/textarea';
import Notice from '@/components/notice';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    index as partnerUpdatesIndex,
    partners as partnerSearch,
    store as sendUpdate,
} from '@/routes/admin/partner-updates';

type Channel = 'email' | 'sms' | 'bell';
type Audience = 'all' | 'activated' | 'onboarding' | 'selected';
type Partner = {
    id: string;
    name: string;
    owner: string | null;
    email: string | null;
};

type Announcement = {
    id: string;
    subject: string | null;
    sms_body: string | null;
    channels: Channel[];
    audience: Audience;
    recipients: number;
    sent_at: string | null;
    sent_by: string | null;
    /** Per channel: how many sent, skipped, failed or still sending. */
    results: Partial<
        Record<
            Channel,
            Partial<Record<'sent' | 'skipped' | 'failed' | 'pending', number>>
        >
    >;
};

type Props = {
    announcements: Announcement[];
    /** How many partners each audience reaches right now. */
    audiences: Record<'all' | 'activated' | 'onboarding', number>;
    sms_max: number;
    /** Whether an emailed update actually reaches anybody right now. */
    email_delivery: { transport: string; delivers: boolean };
    can: { send: boolean };
};

const CHANNELS: Channel[] = ['email', 'sms', 'bell'];
const AUDIENCES: Audience[] = ['all', 'activated', 'onboarding', 'selected'];

/** How many SMS a text takes: 160/153 plain characters, 70/67 with Bangla. */
const smsParts = (text: string): number => {
    if (text.length === 0) {
        return 0;
    }

    // eslint-disable-next-line no-control-regex
    const unicode = /[^\x00-\x7F]/.test(text);
    const single = unicode ? 70 : 160;
    const multi = unicode ? 67 : 153;

    return text.length <= single ? 1 : Math.ceil(text.length / multi);
};

/**
 * Picks the form of a counted line ("{0} none|{1} one|[2,*] :count many") that
 * fits `count`, as Laravel's trans_choice does on the server.
 */
const choose = (line: string, count: number): string => {
    const forms = line.split('|');

    for (const form of forms) {
        const match = form.match(
            /^\s*(?:\{(\d+)\}|\[(\d+),(\d+|\*)\])\s*([\s\S]*)$/,
        );

        if (!match) {
            continue;
        }

        if (match[1] !== undefined && Number(match[1]) === count) {
            return match[4];
        }

        if (match[2] !== undefined) {
            const high = match[3] === '*' ? Infinity : Number(match[3]);

            if (count >= Number(match[2]) && count <= high) {
                return match[4];
            }
        }
    }

    return forms[forms.length - 1].replace(
        /^\s*(?:\{\d+\}|\[\d+,(?:\d+|\*)\])\s*/,
        '',
    );
};

/**
 * Admin → Partner updates: tell Banij's partners something by email, SMS or
 * the notification bell. Email and SMS have their own wording, because an
 * SMS cannot carry what an email can; SMS goes only to verified Bangladeshi
 * mobiles. Below, every update sent and how it went on each channel.
 */
export default function PartnerUpdates({
    announcements,
    audiences,
    sms_max,
    email_delivery,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const count = (key: string, value: number) =>
        choose(t(key, { count: value }), value);
    const [picked, setPicked] = useState<Partner[]>([]);
    const [search, setSearch] = useState('');
    const [found, setFound] = useState<Partner[]>([]);
    // Bumped after a send, so the editor starts empty again.
    const [editorKey, setEditorKey] = useState(0);

    const form = useForm<{
        channels: Channel[];
        audience: Audience;
        account_ids: string[];
        email_subject: string;
        email_body: string;
        sms_body: string;
    }>({
        channels: ['email', 'bell'],
        audience: 'activated',
        account_ids: [],
        email_subject: '',
        email_body: '',
        sms_body: '',
    });

    const has = (channel: Channel) => form.data.channels.includes(channel);

    // Partners to pick from, as the admin types.
    useEffect(() => {
        if (form.data.audience !== 'selected') {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    partnerSearch.url({ query: { search } }),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    },
                );

                if (response.ok) {
                    setFound(
                        ((await response.json()) as { data: Partner[] }).data,
                    );
                }
            } catch {
                // A dropped search is retried by the next keystroke.
            }
        }, 250);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [search, form.data.audience]);

    const toggleChannel = (channel: Channel) =>
        form.setData(
            'channels',
            has(channel)
                ? form.data.channels.filter((item) => item !== channel)
                : [...form.data.channels, channel],
        );

    const pick = (partner: Partner) => {
        if (picked.some((item) => item.id === partner.id)) {
            return;
        }

        const next = [...picked, partner];
        setPicked(next);
        form.setData(
            'account_ids',
            next.map((item) => item.id),
        );
    };

    const unpick = (id: string) => {
        const next = picked.filter((item) => item.id !== id);
        setPicked(next);
        form.setData(
            'account_ids',
            next.map((item) => item.id),
        );
    };

    const reach =
        form.data.audience === 'selected'
            ? picked.length
            : audiences[form.data.audience];

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        const ok = await confirm({
            title: t('announcements.confirm_title'),
            description: t('announcements.confirm_body', {
                audience: count('announcements.audience_count', reach),
                channels: form.data.channels
                    .map((channel) => t(`announcements.channel.${channel}`))
                    .join(', '),
            }),
            confirmLabel: t('announcements.send'),
        });

        if (!ok) {
            return;
        }

        form.post(sendUpdate.url(), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setPicked([]);
                setSearch('');
                setEditorKey((key) => key + 1);
            },
        });
    };

    const parts = smsParts(form.data.sms_body);

    return (
        <>
            <Head title={t('announcements.title')} />

            <PageContainer>
                <PageHeader
                    title={t('announcements.title')}
                    description={t('announcements.description')}
                />

                {!email_delivery.delivers && (
                    <Notice tone="warning">
                        {t('announcements.not_delivering')}
                    </Notice>
                )}

                <div className="grid grid-cols-1 gap-4 sm:gap-6 xl:grid-cols-[minmax(0,1fr)_24rem] xl:items-start">
                    {can.send && (
                        <SectionCard
                            title={t('announcements.compose')}
                            description={t('announcements.compose_help')}
                        >
                            <form onSubmit={submit} className="space-y-6">
                                {/* Who. */}
                                <fieldset className="space-y-2">
                                    <legend className="mb-2 text-sm font-semibold">
                                        {t('announcements.audience')}
                                    </legend>
                                    <div className="grid gap-2 sm:grid-cols-2">
                                        {AUDIENCES.map((audience) => (
                                            <label
                                                key={audience}
                                                className={cn(
                                                    'flex cursor-pointer items-center justify-between gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors',
                                                    form.data.audience ===
                                                        audience
                                                        ? 'border-brand bg-brand-subtle'
                                                        : 'hover:bg-muted/50',
                                                )}
                                            >
                                                <span className="flex items-center gap-2">
                                                    <input
                                                        type="radio"
                                                        name="audience"
                                                        value={audience}
                                                        checked={
                                                            form.data
                                                                .audience ===
                                                            audience
                                                        }
                                                        onChange={() =>
                                                            form.setData(
                                                                'audience',
                                                                audience,
                                                            )
                                                        }
                                                    />
                                                    {t(
                                                        `announcements.audiences.${audience}`,
                                                    )}
                                                </span>
                                                {audience !== 'selected' && (
                                                    <span className="text-muted-foreground text-xs tabular-nums">
                                                        {audiences[audience]}
                                                    </span>
                                                )}
                                            </label>
                                        ))}
                                    </div>
                                    <InputError
                                        message={
                                            form.errors.audience ??
                                            form.errors.account_ids
                                        }
                                    />
                                </fieldset>

                                {form.data.audience === 'selected' && (
                                    <div className="space-y-3">
                                        <Input
                                            type="search"
                                            value={search}
                                            onChange={(event) =>
                                                setSearch(event.target.value)
                                            }
                                            placeholder={t(
                                                'announcements.search_partners',
                                            )}
                                            aria-label={t(
                                                'announcements.search_partners',
                                            )}
                                        />
                                        {found.length > 0 && (
                                            <ul className="max-h-48 divide-y overflow-y-auto rounded-lg border">
                                                {found.map((partner) => (
                                                    <li key={partner.id}>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                pick(partner)
                                                            }
                                                            className="hover:bg-muted/50 flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm"
                                                        >
                                                            <span className="min-w-0">
                                                                <span className="block truncate font-medium">
                                                                    {
                                                                        partner.name
                                                                    }
                                                                </span>
                                                                <span className="text-muted-foreground block truncate text-xs">
                                                                    {[
                                                                        partner.owner,
                                                                        partner.email,
                                                                    ]
                                                                        .filter(
                                                                            Boolean,
                                                                        )
                                                                        .join(
                                                                            ' · ',
                                                                        )}
                                                                </span>
                                                            </span>
                                                        </button>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        <p className="text-muted-foreground text-xs">
                                            {count(
                                                'announcements.selected_count',
                                                picked.length,
                                            )}
                                        </p>
                                        {picked.length > 0 && (
                                            <div className="flex flex-wrap gap-2">
                                                {picked.map((partner) => (
                                                    <span
                                                        key={partner.id}
                                                        className="bg-muted inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs"
                                                    >
                                                        {partner.name}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                unpick(
                                                                    partner.id,
                                                                )
                                                            }
                                                            aria-label={`${t('announcements.remove')} ${partner.name}`}
                                                            className="hover:text-foreground text-muted-foreground"
                                                        >
                                                            <X className="size-3" />
                                                        </button>
                                                    </span>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* How. */}
                                <fieldset className="space-y-2">
                                    <legend className="mb-2 text-sm font-semibold">
                                        {t('announcements.channels')}
                                    </legend>
                                    <div className="grid gap-2 sm:grid-cols-3">
                                        {CHANNELS.map((channel) => (
                                            <label
                                                key={channel}
                                                className={cn(
                                                    'flex cursor-pointer flex-col gap-1 rounded-lg border px-3 py-2.5 text-sm transition-colors',
                                                    has(channel)
                                                        ? 'border-brand bg-brand-subtle'
                                                        : 'hover:bg-muted/50',
                                                )}
                                            >
                                                <span className="flex items-center gap-2 font-medium">
                                                    <input
                                                        type="checkbox"
                                                        checked={has(channel)}
                                                        onChange={() =>
                                                            toggleChannel(
                                                                channel,
                                                            )
                                                        }
                                                    />
                                                    {t(
                                                        `announcements.channel.${channel}`,
                                                    )}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    {t(
                                                        `announcements.channel_help.${channel}`,
                                                    )}
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                    <InputError
                                        message={form.errors.channels}
                                    />
                                </fieldset>

                                {(has('email') || has('bell')) && (
                                    <section className="space-y-4 rounded-xl border p-4">
                                        <h3 className="text-sm font-semibold">
                                            {t('announcements.email_section')}
                                        </h3>
                                        <div className="grid gap-2">
                                            <Label htmlFor="update-subject">
                                                {t(
                                                    'announcements.email_subject',
                                                )}
                                            </Label>
                                            <Input
                                                id="update-subject"
                                                value={form.data.email_subject}
                                                maxLength={200}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'email_subject',
                                                        event.target.value,
                                                    )
                                                }
                                                aria-invalid={
                                                    form.errors.email_subject
                                                        ? true
                                                        : undefined
                                                }
                                            />
                                            <InputError
                                                message={
                                                    form.errors.email_subject
                                                }
                                            />
                                        </div>
                                        {has('email') && (
                                            <div className="grid gap-2">
                                                <Label htmlFor="update-body">
                                                    {t(
                                                        'announcements.email_body',
                                                    )}
                                                </Label>
                                                <RichTextEditor
                                                    key={editorKey}
                                                    id="update-body"
                                                    name="email_body"
                                                    maxLength={50000}
                                                    invalid={Boolean(
                                                        form.errors.email_body,
                                                    )}
                                                    onChange={(html) =>
                                                        form.setData(
                                                            'email_body',
                                                            html,
                                                        )
                                                    }
                                                />
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'announcements.email_body_help',
                                                    )}
                                                </p>
                                                <InputError
                                                    message={
                                                        form.errors.email_body
                                                    }
                                                />
                                            </div>
                                        )}
                                    </section>
                                )}

                                {has('sms') && (
                                    <section className="space-y-2 rounded-xl border p-4">
                                        <h3 className="text-sm font-semibold">
                                            {t('announcements.sms_section')}
                                        </h3>
                                        <Label htmlFor="update-sms">
                                            {t('announcements.sms_body')}
                                        </Label>
                                        <Textarea
                                            id="update-sms"
                                            rows={3}
                                            value={form.data.sms_body}
                                            maxLength={sms_max}
                                            onChange={(event) =>
                                                form.setData(
                                                    'sms_body',
                                                    event.target.value,
                                                )
                                            }
                                            aria-invalid={
                                                form.errors.sms_body
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <p className="text-muted-foreground text-xs tabular-nums">
                                            {t('announcements.sms_counter', {
                                                count: form.data.sms_body
                                                    .length,
                                                max: sms_max,
                                                parts,
                                            })}
                                        </p>
                                        <InputError
                                            message={form.errors.sms_body}
                                        />
                                    </section>
                                )}

                                <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                                    <span className="text-muted-foreground text-sm">
                                        {count(
                                            'announcements.audience_count',
                                            reach,
                                        )}
                                    </span>
                                    <Button
                                        type="submit"
                                        disabled={
                                            form.processing ||
                                            form.data.channels.length === 0 ||
                                            reach === 0
                                        }
                                        className="w-full sm:w-auto"
                                    >
                                        <Send aria-hidden="true" />
                                        {t('announcements.send')}
                                    </Button>
                                </div>
                            </form>
                        </SectionCard>
                    )}

                    {/* What was sent, and how it went on each channel. */}
                    <SectionCard
                        title={t('announcements.history')}
                        contentClassName="p-0"
                    >
                        {announcements.length === 0 ? (
                            <div className="p-4 sm:p-5">
                                <EmptyState
                                    icon={Megaphone}
                                    title={t('announcements.history_empty')}
                                />
                            </div>
                        ) : (
                            <ul className="divide-y">
                                {announcements.map((item) => (
                                    <li
                                        key={item.id}
                                        className="space-y-2 px-4 py-4 sm:px-5"
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <p className="min-w-0 font-medium break-words">
                                                {item.subject ??
                                                    item.sms_body ??
                                                    '—'}
                                            </p>
                                            <span className="text-muted-foreground shrink-0 text-xs">
                                                {item.sent_at
                                                    ? new Date(
                                                          item.sent_at,
                                                      ).toLocaleDateString(
                                                          locale,
                                                      )
                                                    : ''}
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                `announcements.audiences.${item.audience}`,
                                            )}{' '}
                                            ·{' '}
                                            {count(
                                                'announcements.recipients',
                                                item.recipients,
                                            )}
                                            {item.sent_by &&
                                                ` · ${t('announcements.sent_by', { name: item.sent_by })}`}
                                        </p>
                                        <div className="flex flex-wrap gap-1.5">
                                            {item.channels.map((channel) => {
                                                const result =
                                                    item.results[channel] ?? {};

                                                return (
                                                    <StatusPill
                                                        key={channel}
                                                        tone={
                                                            (result.failed ??
                                                                0) > 0
                                                                ? 'warning'
                                                                : 'success'
                                                        }
                                                        label={`${t(`announcements.channel.${channel}`)}: ${
                                                            [
                                                                result.sent &&
                                                                    t(
                                                                        'announcements.results.sent',
                                                                        {
                                                                            count: result.sent,
                                                                        },
                                                                    ),
                                                                result.skipped &&
                                                                    t(
                                                                        'announcements.results.skipped',
                                                                        {
                                                                            count: result.skipped,
                                                                        },
                                                                    ),
                                                                result.failed &&
                                                                    t(
                                                                        'announcements.results.failed',
                                                                        {
                                                                            count: result.failed,
                                                                        },
                                                                    ),
                                                                result.pending &&
                                                                    t(
                                                                        'announcements.results.pending',
                                                                        {
                                                                            count: result.pending,
                                                                        },
                                                                    ),
                                                            ]
                                                                .filter(Boolean)
                                                                .join(', ') ||
                                                            '…'
                                                        }`}
                                                    />
                                                );
                                            })}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                </div>
            </PageContainer>
        </>
    );
}

PartnerUpdates.layout = {
    breadcrumbs: [
        { title: 'announcements.title', href: partnerUpdatesIndex() },
    ],
};
