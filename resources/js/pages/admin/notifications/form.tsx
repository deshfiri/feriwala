import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CalendarClock, Save, Send, X } from '@/components/icons';
import ChoiceGroup from '@/components/forms/choice-group';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import RichTextEditor from '@/components/forms/rich-text-editor';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { channelNames, smsParts } from '@/lib/announcements';
import { toInstant, toLocalInput } from '@/lib/datetime-local';
import { cn } from '@/lib/utils';
import {
    create,
    index,
    recipients as recipientSearch,
    show,
    store,
    update,
} from '@/routes/admin/notifications';
import type {
    NotificationAudience,
    NotificationChannel,
    NotificationLanguage,
    NotificationOption,
    NotificationPanel,
    NotificationRecipient,
    NotificationStatus,
} from '@/types/announcements';

type Editing = {
    id: string;
    kind: string;
    locale: NotificationLanguage;
    channels: NotificationChannel[];
    audience: NotificationAudience;
    email_subject: string | null;
    email_body: string | null;
    sms_body: string | null;
    status: NotificationStatus;
    scheduled_at: string | null;
    selected: NotificationRecipient[];
};

type Props = {
    panel: NotificationPanel;
    notification: Editing | null;
    /** English and Bangla, each by its own name. */
    languages: { value: NotificationLanguage; label: string }[];
    kinds: NotificationOption[];
    /** How many each audience reaches right now. */
    audiences: Record<'all' | 'activated' | 'onboarding', number>;
    sms_max: number;
    /** Whether an emailed notification actually reaches anybody right now. */
    email_delivery: { transport: string; delivers: boolean };
};

type Intent = 'draft' | 'schedule' | 'publish';

const CHANNELS: NotificationChannel[] = ['email', 'sms', 'bell'];
const AUDIENCES: NotificationAudience[] = [
    'all',
    'activated',
    'onboarding',
    'selected',
];

/**
 * Write or change a notification for partners or vendors: the language it is
 * sent in (greeting, label and sign-off included), its kind (a label only), who it goes to, by which channels, the email and SMS wording, and
 * whether it goes out now or at a set time. "Save draft" keeps it unfinished.
 */
export default function NotificationForm({
    panel,
    notification,
    languages,
    kinds,
    audiences,
    sms_max,
    email_delivery,
}: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const editing = notification !== null;

    const [picked, setPicked] = useState<NotificationRecipient[]>(
        notification?.selected ?? [],
    );
    const [search, setSearch] = useState('');
    const [found, setFound] = useState<NotificationRecipient[]>([]);
    const [when, setWhen] = useState<'publish' | 'schedule'>(
        notification?.status === 'scheduled' ? 'schedule' : 'publish',
    );
    const [scheduledAt, setScheduledAt] = useState(
        toLocalInput(notification?.scheduled_at),
    );

    const form = useForm<{
        locale: NotificationLanguage;
        kind: string;
        channels: NotificationChannel[];
        audience: NotificationAudience;
        account_ids: string[];
        email_subject: string;
        email_body: string;
        sms_body: string;
    }>({
        locale: notification?.locale ?? 'en',
        kind: notification?.kind ?? kinds[0]?.value ?? 'announcement',
        channels: notification?.channels ?? ['email', 'bell'],
        audience: notification?.audience ?? 'activated',
        account_ids: (notification?.selected ?? []).map((one) => one.id),
        email_subject: notification?.email_subject ?? '',
        email_body: notification?.email_body ?? '',
        sms_body: notification?.sms_body ?? '',
    });

    const has = (channel: NotificationChannel) =>
        form.data.channels.includes(channel);

    // Partners or vendors to pick from, as the admin types.
    useEffect(() => {
        if (form.data.audience !== 'selected') {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    recipientSearch.url(panel, { query: { search } }),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    },
                );

                if (response.ok) {
                    setFound(
                        (
                            (await response.json()) as {
                                data: NotificationRecipient[];
                            }
                        ).data,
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
    }, [search, form.data.audience, panel]);

    const toggleChannel = (channel: NotificationChannel) =>
        form.setData(
            'channels',
            has(channel)
                ? form.data.channels.filter((item) => item !== channel)
                : [...form.data.channels, channel],
        );

    const choose = (next: NotificationRecipient[]) => {
        setPicked(next);
        form.setData(
            'account_ids',
            next.map((item) => item.id),
        );
    };

    const pick = (recipient: NotificationRecipient) => {
        if (!picked.some((item) => item.id === recipient.id)) {
            choose([...picked, recipient]);
        }
    };

    const reach =
        form.data.audience === 'selected'
            ? picked.length
            : audiences[form.data.audience];

    const submit = async (intent: Intent) => {
        if (intent === 'publish') {
            const ok = await confirm({
                title: t('announcements.confirm_publish_title'),
                description: t('announcements.confirm_publish_body', {
                    audience: t(`announcements.audience_count.${panel}`, {
                        count: reach,
                    }),
                    channels: channelNames(form.data.channels, t),
                }),
                confirmLabel: t('announcements.save.publish'),
                destructive: false,
            });

            if (!ok) {
                return;
            }
        }

        form.transform((data) => ({
            ...data,
            intent,
            scheduled_at: intent === 'schedule' ? toInstant(scheduledAt) : null,
        }));

        const options = { preserveScroll: true };

        if (notification === null) {
            form.post(store.url(panel), options);
        } else {
            form.put(update.url([panel, notification.id]), options);
        }
    };

    const parts = smsParts(form.data.sms_body);
    const errors = form.errors as Partial<Record<string, string>>;
    const backHref =
        notification === null ? index(panel) : show([panel, notification.id]);

    return (
        <>
            <Head
                title={t(editing ? 'announcements.edit' : 'announcements.new')}
            />

            <PageContainer width="narrow">
                <PageHeader
                    title={t(
                        editing ? 'announcements.edit' : 'announcements.new',
                    )}
                    back={{
                        href: backHref,
                        label: t('announcements.back'),
                    }}
                />

                {has('email') && !email_delivery.delivers && (
                    <Notice tone="warning">
                        {t('announcements.not_delivering')}
                    </Notice>
                )}

                <SectionCard title={t('announcements.details')}>
                    <div className="space-y-6">
                        <div className="space-y-2">
                            <ChoiceGroup<NotificationLanguage>
                                name="locale"
                                label={t('announcements.language')}
                                value={form.data.locale}
                                onChange={(locale) =>
                                    form.setData('locale', locale)
                                }
                                choices={languages}
                            />
                            <InputError message={form.errors.locale} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="notification-kind">
                                {t('announcements.kind')}
                            </Label>
                            <NativeSelect
                                id="notification-kind"
                                value={form.data.kind}
                                onChange={(event) =>
                                    form.setData('kind', event.target.value)
                                }
                            >
                                {kinds.map((kind) => (
                                    <option key={kind.value} value={kind.value}>
                                        {kind.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError message={form.errors.kind} />
                        </div>

                        <div className="space-y-3">
                            <ChoiceGroup<NotificationAudience>
                                name="audience"
                                label={t('announcements.audience')}
                                value={form.data.audience}
                                onChange={(audience) =>
                                    form.setData('audience', audience)
                                }
                                choices={AUDIENCES.map((audience) => ({
                                    value: audience,
                                    label: t(
                                        `announcements.audiences.${panel}.${audience}`,
                                    ),
                                    hint:
                                        audience === 'selected'
                                            ? undefined
                                            : t(
                                                  `announcements.audience_count.${panel}`,
                                                  {
                                                      count: audiences[
                                                          audience
                                                      ],
                                                  },
                                              ),
                                }))}
                            />
                            <InputError
                                message={
                                    form.errors.audience ?? errors.account_ids
                                }
                            />

                            {form.data.audience === 'selected' && (
                                <div className="space-y-3">
                                    <Input
                                        type="search"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        placeholder={t(
                                            `common.search.${panel}`,
                                        )}
                                        title={t(
                                            `announcements.panels.${panel}.search`,
                                        )}
                                        aria-label={t(
                                            `announcements.panels.${panel}.search`,
                                        )}
                                    />
                                    {found.length > 0 && (
                                        <ul className="max-h-48 divide-y overflow-y-auto rounded-lg border">
                                            {found.map((recipient) => (
                                                <li key={recipient.id}>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            pick(recipient)
                                                        }
                                                        className="hover:bg-muted/50 flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm"
                                                    >
                                                        <span className="min-w-0">
                                                            <span className="block truncate font-medium">
                                                                {recipient.name}
                                                            </span>
                                                            <span className="text-muted-foreground block truncate text-xs">
                                                                {[
                                                                    recipient.owner,
                                                                    recipient.email,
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
                                    <p className="text-muted-foreground text-sm">
                                        {t(
                                            `announcements.selected_count.${panel}`,
                                            { count: picked.length },
                                        )}
                                    </p>
                                    {picked.length > 0 && (
                                        <div className="flex flex-wrap gap-2">
                                            {picked.map((recipient) => (
                                                <span
                                                    key={recipient.id}
                                                    className="bg-muted inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs"
                                                >
                                                    {recipient.name}
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            choose(
                                                                picked.filter(
                                                                    (item) =>
                                                                        item.id !==
                                                                        recipient.id,
                                                                ),
                                                            )
                                                        }
                                                        aria-label={`${t('announcements.remove')} ${recipient.name}`}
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
                        </div>

                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">
                                {t('announcements.channels')}
                            </legend>
                            <div className="grid gap-2 sm:grid-cols-3">
                                {CHANNELS.map((channel) => (
                                    <label
                                        key={channel}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors',
                                            'has-[:focus-visible]:ring-ring/50 has-[:focus-visible]:ring-[3px]',
                                            has(channel)
                                                ? 'border-brand bg-brand-subtle'
                                                : 'border-input hover:bg-muted/60',
                                        )}
                                    >
                                        <input
                                            type="checkbox"
                                            checked={has(channel)}
                                            onChange={() =>
                                                toggleChannel(channel)
                                            }
                                            className="accent-brand size-4"
                                        />
                                        <span className="font-medium">
                                            {t(
                                                `announcements.channel.${channel}`,
                                            )}
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <InputError message={form.errors.channels} />
                        </fieldset>
                    </div>
                </SectionCard>

                {(has('email') || has('bell')) && (
                    <SectionCard title={t('announcements.email_section')}>
                        <div className="space-y-4">
                            <div className="grid gap-2">
                                <Label htmlFor="notification-subject">
                                    {t('announcements.email_subject')}
                                </Label>
                                <Input
                                    id="notification-subject"
                                    lang={form.data.locale}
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
                                    placeholder={t('placeholder.email_subject')}
                                />
                                <InputError
                                    message={form.errors.email_subject}
                                />
                            </div>
                            {has('email') && (
                                <div className="grid gap-2">
                                    <Label htmlFor="notification-body">
                                        {t('announcements.email_body')}
                                    </Label>
                                    <RichTextEditor
                                        id="notification-body"
                                        name="email_body"
                                        lang={form.data.locale}
                                        defaultValue={notification?.email_body}
                                        maxLength={50000}
                                        invalid={Boolean(
                                            form.errors.email_body,
                                        )}
                                        onChange={(html) =>
                                            form.setData('email_body', html)
                                        }
                                        placeholder={t('placeholder.message')}
                                    />
                                    <InputError
                                        message={form.errors.email_body}
                                    />
                                </div>
                            )}
                        </div>
                    </SectionCard>
                )}

                {has('sms') && (
                    <SectionCard title={t('announcements.sms_section')}>
                        <div className="grid gap-2">
                            <Label htmlFor="notification-sms">
                                {t('announcements.sms_body')}
                            </Label>
                            <Textarea
                                id="notification-sms"
                                lang={form.data.locale}
                                rows={3}
                                value={form.data.sms_body}
                                maxLength={sms_max}
                                onChange={(event) =>
                                    form.setData('sms_body', event.target.value)
                                }
                                aria-invalid={
                                    form.errors.sms_body ? true : undefined
                                }
                                placeholder={t('placeholder.message')}
                            />
                            <p className="text-muted-foreground text-sm tabular-nums">
                                {t('announcements.sms_counter', {
                                    count: form.data.sms_body.length,
                                    max: sms_max,
                                    parts,
                                })}
                            </p>
                            <InputError message={form.errors.sms_body} />
                        </div>
                    </SectionCard>
                )}

                <SectionCard title={t('announcements.when')}>
                    <div className="space-y-4">
                        <ChoiceGroup<'publish' | 'schedule'>
                            name="when"
                            label={t('announcements.when')}
                            className="[&>legend]:sr-only"
                            value={when}
                            onChange={setWhen}
                            choices={[
                                {
                                    value: 'publish',
                                    label: t(
                                        'announcements.when_options.publish',
                                    ),
                                },
                                {
                                    value: 'schedule',
                                    label: t(
                                        'announcements.when_options.schedule',
                                    ),
                                },
                            ]}
                        />
                        {when === 'schedule' && (
                            <div className="grid gap-2 sm:max-w-xs">
                                <Label htmlFor="notification-at">
                                    {t('announcements.scheduled_at')}
                                </Label>
                                <DateField
                                    id="notification-at"
                                    time
                                    value={scheduledAt}
                                    onChange={(value) => setScheduledAt(value)}
                                    aria-invalid={
                                        errors.scheduled_at ? true : undefined
                                    }
                                />
                                <p className="text-muted-foreground text-sm">
                                    {t('announcements.scheduled_help')}
                                </p>
                                <InputError message={errors.scheduled_at} />
                            </div>
                        )}
                    </div>
                </SectionCard>

                <div className="space-y-3">
                    <InputError message={errors.intent} />
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
                        <Button variant="ghost" asChild>
                            <Link href={backHref}>
                                {t('announcements.cancel')}
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => void submit('draft')}
                        >
                            <Save className="size-4" aria-hidden="true" />
                            {t('announcements.save.draft')}
                        </Button>
                        {when === 'schedule' ? (
                            <Button
                                type="button"
                                disabled={
                                    form.processing ||
                                    form.data.channels.length === 0 ||
                                    scheduledAt === ''
                                }
                                onClick={() => void submit('schedule')}
                            >
                                <CalendarClock
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('announcements.save.schedule')}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                disabled={
                                    form.processing ||
                                    form.data.channels.length === 0 ||
                                    reach === 0
                                }
                                onClick={() => void submit('publish')}
                            >
                                <Send className="size-4" aria-hidden="true" />
                                {t('announcements.save.publish')}
                            </Button>
                        )}
                    </div>
                </div>
            </PageContainer>
        </>
    );
}

NotificationForm.layout = ({
    panel,
    notification,
}: {
    panel: NotificationPanel;
    notification: Editing | null;
}) => ({
    breadcrumbs: [
        {
            title: `announcements.panels.${panel}.title`,
            href: index(panel),
        },
        notification === null
            ? { title: 'announcements.new', href: create(panel) }
            : {
                  title: 'announcements.edit',
                  href: show([panel, notification.id]),
              },
    ],
});
