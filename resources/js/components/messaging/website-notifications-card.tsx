import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

export type WebsiteNotifications = {
    email: { enabled: boolean; events: string[] };
    sms: { enabled: boolean; events: string[] };
    /** Every moment a customer can be told about, in order. */
    events: string[];
    /** What one SMS part costs this shop. */
    sms_price: Money;
    /** Sent SMS whose charge is still to be taken from the wallet. */
    owed: { count: number; amount: Money };
    /** SMS charged this month, and what they cost. */
    this_month: { count: number; amount: Money };
    /** The latest charged SMS: paid from the wallet or waiting for money. */
    history?: SmsCharge[];
};

type SmsCharge = {
    id: number;
    kind:
        | 'order_update'
        | 'customer_code'
        | 'password_reset'
        | 'unfinished_order'
        | 'other';
    recipient: string;
    sent_at: string | null;
    segments: number;
    amount: Money;
    status: 'paid' | 'pending';
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * A website's customer notifications (D42): email (free) and SMS (charged to
 * the owner's wallet), each on or off and chosen per moment of the order.
 */
export default function WebsiteNotificationsCard({
    notifications,
    form,
}: {
    notifications: WebsiteNotifications;
    form: FormTarget;
}) {
    const { t, locale } = useTranslation();
    const price = notifications.sms_price.formatted;
    const history = notifications.history ?? [];

    const channel = (name: 'email' | 'sms') => (
        <fieldset className="space-y-2" data-test={`notifications-${name}`}>
            <input type="hidden" name={`${name}[enabled]`} value="0" />
            <label className="flex items-center gap-2 text-sm font-medium">
                <input
                    type="checkbox"
                    name={`${name}[enabled]`}
                    value="1"
                    defaultChecked={notifications[name].enabled}
                />
                {name === 'email'
                    ? t('messaging.website.email')
                    : t('messaging.website.sms', { price })}
            </label>
            {name === 'sms' && (
                <p
                    className="text-muted-foreground ml-6 text-xs"
                    data-test="sms-terms"
                >
                    {t('messaging.website.sms_terms', { price })}
                </p>
            )}
            <div className="text-muted-foreground ml-6 text-xs">
                {t('messaging.website.events_label')}
            </div>
            <div className="ml-6 grid gap-1 sm:grid-cols-2">
                {notifications.events.map((event) => (
                    <label
                        key={event}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            name={`${name}[events][]`}
                            value={event}
                            defaultChecked={notifications[name].events.includes(
                                event,
                            )}
                        />
                        {t(`messaging.website.events.${event}`)}
                    </label>
                ))}
            </div>
        </fieldset>
    );

    return (
        <EditCard
            summary={(['email', 'sms'] as const).map((name) => ({
                label:
                    name === 'email'
                        ? t('messaging.website.email')
                        : t('messaging.website.sms', { price }),
                wide: true,
                value:
                    notifications[name].enabled &&
                    notifications[name].events.length > 0
                        ? notifications[name].events
                              .map((event) =>
                                  t(`messaging.website.events.${event}`),
                              )
                              .join(', ')
                        : t('common.saved.off'),
            }))}
            after={
                <div className="text-muted-foreground space-y-1 text-xs">
                    {notifications.owed.count > 0 && (
                        <p data-test="sms-owed" className="text-warning">
                            {t('messaging.website.owed', {
                                count: notifications.owed.count,
                                amount: notifications.owed.amount.formatted,
                            })}
                        </p>
                    )}
                    <p data-test="sms-this-month">
                        {t('messaging.website.charged_month', {
                            count: notifications.this_month.count,
                            amount: notifications.this_month.amount.formatted,
                        })}
                    </p>
                    <p>{t('messaging.website.mandatory')}</p>

                    <div data-test="sms-history" className="pt-3">
                        <p className="text-foreground mb-1 font-medium">
                            {t('messaging.website.history.title')}
                        </p>
                        {history.length === 0 ? (
                            <p>{t('messaging.website.history.empty')}</p>
                        ) : (
                            <ul className="divide-y rounded-md border">
                                {history.map((sms) => (
                                    <li
                                        key={sms.id}
                                        className="flex flex-wrap items-center gap-x-3 gap-y-0.5 px-3 py-2"
                                    >
                                        <span className="text-foreground">
                                            {t(
                                                `messaging.website.history.kinds.${sms.kind}`,
                                            )}
                                        </span>
                                        <span className="tabular-nums">
                                            {sms.recipient}
                                        </span>
                                        <span>
                                            {sms.sent_at
                                                ? new Date(
                                                      sms.sent_at,
                                                  ).toLocaleString(locale)
                                                : '—'}
                                        </span>
                                        <span>
                                            {t(
                                                'messaging.website.history.parts',
                                                {
                                                    count: sms.segments,
                                                },
                                            )}
                                        </span>
                                        <span className="ms-auto flex items-center gap-2">
                                            <span className="text-foreground tabular-nums">
                                                {sms.amount.formatted}
                                            </span>
                                            <span
                                                className={
                                                    sms.status === 'paid'
                                                        ? 'text-success'
                                                        : 'text-warning'
                                                }
                                            >
                                                {t(
                                                    `messaging.website.history.${sms.status}`,
                                                )}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            }
            title={t('messaging.website.title')}
            description={t('messaging.website.description')}
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
                className="space-y-5"
            >
                {({ processing, errors }) => (
                    <>
                        {channel('email')}
                        {channel('sms')}

                        <InputError
                            message={
                                errors.email ?? errors.sms ?? errors.website
                            }
                        />
                        <Button type="submit" size="sm" disabled={processing}>
                            {processing && <Spinner />}
                            {t('messaging.website.save')}
                        </Button>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
