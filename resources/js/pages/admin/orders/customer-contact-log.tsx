import { CalendarClock, PhoneIncoming, PhoneOutgoing } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { xsrfToken } from '@/lib/xsrf';

export type CustomerContact = {
    id: string;
    channel: string;
    direction: 'outbound' | 'inbound';
    outcome: string;
    outcome_tone: StatusTone;
    summary: string | null;
    next_step: string | null;
    follow_up_at: string | null;
    author: string;
    at: string;
};

export type CustomerContactLogData = {
    entries: CustomerContact[];
    url: string;
    can_add: boolean;
};

const CHANNELS = ['call', 'sms', 'whatsapp', 'email', 'other'];
const OUTCOMES = [
    'reached',
    'no_answer',
    'busy',
    'switched_off',
    'wrong_number',
    'left_message',
];

type Draft = {
    channel: string;
    direction: 'outbound' | 'inbound';
    outcome: string;
    summary: string;
    next_step: string;
    follow_up_at: string;
};

const EMPTY: Draft = {
    channel: 'call',
    direction: 'outbound',
    outcome: 'reached',
    summary: '',
    next_step: '',
    follow_up_at: '',
};

/**
 * The customer contact log on an order (D59): every call or message staff had
 * with the customer — reached or not, what they said, what happens next — so
 * everyone working the order sees the same history. Entries are kept as
 * written; a wrong one is answered by another.
 */
export default function CustomerContactLog({
    log,
}: {
    log: CustomerContactLogData;
}) {
    const { t, locale } = useTranslation();
    const [entries, setEntries] = useState(log.entries);
    const [draft, setDraft] = useState<Draft>(EMPTY);
    const [open, setOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState(false);
    const at = (value: string) => new Date(value).toLocaleString(locale);
    const set = <K extends keyof Draft>(key: K, value: Draft[K]) =>
        setDraft((current) => ({ ...current, [key]: value }));
    const summaryRequired = draft.outcome === 'reached';

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        // One entry at a time: a second click while saving logs nothing.
        if (saving) {
            return;
        }

        setSaving(true);
        setFailed(false);
        setErrors({});

        try {
            const response = await fetch(log.url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    ...draft,
                    summary: draft.summary.trim() || null,
                    next_step: draft.next_step.trim() || null,
                    follow_up_at: draft.follow_up_at || null,
                }),
                credentials: 'same-origin',
            });

            if (response.status === 422) {
                const answer = (await response.json()) as {
                    errors?: Record<string, string[]>;
                };

                setErrors(
                    Object.fromEntries(
                        Object.entries(answer.errors ?? {}).map(
                            ([key, messages]) => [key, messages[0] ?? ''],
                        ),
                    ),
                );

                return;
            }

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as {
                contact: CustomerContact;
            };

            setEntries((current) => [answer.contact, ...current]);
            setDraft(EMPTY);
            setOpen(false);
        } catch {
            setFailed(true);
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="space-y-3" data-test="customer-contact-log">
            <p className="text-muted-foreground text-xs">
                {t('orders.contacts.help')}
            </p>

            {log.can_add && !open && (
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => setOpen(true)}
                    data-test="customer-contact-open"
                >
                    {t('orders.contacts.log')}
                </Button>
            )}

            {log.can_add && open && (
                <form
                    onSubmit={submit}
                    className="bg-muted/40 space-y-3 rounded-lg border p-3"
                    data-test="customer-contact-form"
                >
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="contact-channel">
                                {t('orders.contacts.fields.channel')}
                            </Label>
                            <NativeSelect
                                id="contact-channel"
                                size="sm"
                                value={draft.channel}
                                onChange={(event) =>
                                    set('channel', event.target.value)
                                }
                            >
                                {CHANNELS.map((value) => (
                                    <option key={value} value={value}>
                                        {t(`orders.contacts.channels.${value}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="contact-direction">
                                {t('orders.contacts.fields.direction')}
                            </Label>
                            <NativeSelect
                                id="contact-direction"
                                size="sm"
                                value={draft.direction}
                                onChange={(event) =>
                                    set(
                                        'direction',
                                        event.target
                                            .value as Draft['direction'],
                                    )
                                }
                            >
                                <option value="outbound">
                                    {t('orders.contacts.directions.outbound')}
                                </option>
                                <option value="inbound">
                                    {t('orders.contacts.directions.inbound')}
                                </option>
                            </NativeSelect>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="contact-outcome">
                                {t('orders.contacts.fields.outcome')}
                            </Label>
                            <NativeSelect
                                id="contact-outcome"
                                size="sm"
                                value={draft.outcome}
                                onChange={(event) =>
                                    set('outcome', event.target.value)
                                }
                            >
                                {OUTCOMES.map((value) => (
                                    <option key={value} value={value}>
                                        {t(`orders.contacts.outcomes.${value}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError message={errors.outcome} />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="contact-summary">
                            {t(
                                summaryRequired
                                    ? 'orders.contacts.fields.summary'
                                    : 'orders.contacts.fields.summary_optional',
                            )}
                        </Label>
                        <Textarea
                            id="contact-summary"
                            value={draft.summary}
                            onChange={(event) =>
                                set('summary', event.target.value)
                            }
                            placeholder={t(
                                'orders.contacts.summary_placeholder',
                            )}
                            maxLength={2000}
                            rows={3}
                            required={summaryRequired}
                            aria-invalid={errors.summary ? true : undefined}
                        />
                        <InputError message={errors.summary} />
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="contact-next-step">
                                {t('orders.contacts.fields.next_step')}
                            </Label>
                            <Input
                                id="contact-next-step"
                                value={draft.next_step}
                                onChange={(event) =>
                                    set('next_step', event.target.value)
                                }
                                maxLength={500}
                                placeholder={t(
                                    'orders.contacts.next_step_placeholder',
                                )}
                                aria-invalid={
                                    errors.next_step ? true : undefined
                                }
                            />
                            <InputError message={errors.next_step} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="contact-follow-up">
                                {t('orders.contacts.fields.follow_up_at')}
                            </Label>
                            <Input
                                id="contact-follow-up"
                                type="datetime-local"
                                value={draft.follow_up_at}
                                onChange={(event) =>
                                    set('follow_up_at', event.target.value)
                                }
                                aria-invalid={
                                    errors.follow_up_at ? true : undefined
                                }
                            />
                            <InputError message={errors.follow_up_at} />
                        </div>
                    </div>

                    {failed && (
                        <p className="text-destructive text-sm" role="alert">
                            {t('orders.contacts.failed')}
                        </p>
                    )}

                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" size="sm" disabled={saving}>
                            {saving
                                ? t('orders.contacts.saving')
                                : t('orders.contacts.save')}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            disabled={saving}
                            onClick={() => {
                                setOpen(false);
                                setErrors({});
                            }}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                    </div>
                </form>
            )}

            {entries.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('orders.contacts.empty')}
                </p>
            ) : (
                <ol className="space-y-2">
                    {entries.map((entry) => (
                        <li
                            key={entry.id}
                            className="space-y-1.5 rounded-md border p-3"
                            data-test="customer-contact-entry"
                        >
                            <div className="flex flex-wrap items-center gap-2 text-sm">
                                {entry.direction === 'inbound' ? (
                                    <PhoneIncoming
                                        className="text-muted-foreground size-4"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <PhoneOutgoing
                                        className="text-muted-foreground size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                <span className="font-medium">
                                    {t(
                                        `orders.contacts.channels.${entry.channel}`,
                                    )}
                                    {' · '}
                                    {t(
                                        `orders.contacts.directions.${entry.direction}`,
                                    )}
                                </span>
                                <StatusPill
                                    tone={entry.outcome_tone}
                                    label={t(
                                        `orders.contacts.outcomes.${entry.outcome}`,
                                    )}
                                />
                            </div>
                            {entry.summary && (
                                <p className="text-sm whitespace-pre-wrap">
                                    {entry.summary}
                                </p>
                            )}
                            {entry.next_step && (
                                <p className="text-sm">
                                    <span className="text-muted-foreground">
                                        {t('orders.contacts.fields.next_step')}:
                                    </span>{' '}
                                    {entry.next_step}
                                </p>
                            )}
                            {entry.follow_up_at && (
                                <p className="text-muted-foreground flex items-center gap-1 text-xs">
                                    <CalendarClock
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {t('orders.contacts.follow_up', {
                                        at: at(entry.follow_up_at),
                                    })}
                                </p>
                            )}
                            <p className="text-muted-foreground text-xs">
                                {entry.author} · {at(entry.at)}
                            </p>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
