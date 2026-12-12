import { Link } from '@inertiajs/react';
import { Check, Circle } from 'lucide-react';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { websiteHealthTone } from '@/lib/website';
import {
    overviewUrl,
    settingsUrl,
    type OverviewSection,
    type SettingsSection,
} from '@/lib/website-sections';
import { index as messages } from '@/routes/websites/messages';
import { index as products } from '@/routes/websites/products';
import type { WebsiteDetail } from '@/types/website';

export type WebsiteFigures = {
    products: number;
    orders: number;
    open_orders: number;
    coupons: number;
};

type Props = {
    website: WebsiteDetail;
    figures?: WebsiteFigures;
    /** Bills waiting to be paid. */
    unpaid: number;
    canManage: boolean;
};

/**
 * The first page of one website: what needs attention, how the shop is doing,
 * what is still to set up, and one big button for everything that can be done.
 */
export default function WebsiteHome({
    website,
    figures,
    unpaid,
    canManage,
}: Props) {
    const { t, locale } = useTranslation();
    const section = (name: SettingsSection) => settingsUrl(website.id, name);
    const part = (name: OverviewSection) => overviewUrl(website.id, name);
    const unread = website.unread_messages ?? 0;

    const todo: { key: string; done: boolean; href: string }[] = [
        {
            key: 'logo',
            done: website.logo_url !== null,
            href: section('design'),
        },
        {
            key: 'contact',
            done: Boolean(website.contact.phone && website.contact.email),
            href: section('details'),
        },
        {
            key: 'pictures',
            done:
                website.banner_url !== null ||
                (website.slides ?? []).some((slide) => slide.is_active),
            href: section('home'),
        },
        {
            key: 'social',
            done: Object.values(website.social_links ?? {}).some(Boolean),
            href: section('social'),
        },
        ...(figures
            ? [
                  {
                      key: 'products',
                      done: figures.products > 0,
                      href: products.url(website.id),
                  },
              ]
            : []),
    ];
    const done = todo.filter((item) => item.done).length;

    return (
        <>
            {unpaid > 0 && (
                <Attention
                    text={t('website.home.bill_due', { count: String(unpaid) })}
                    action={t('website.home.bill_pay')}
                    href={part('billing')}
                />
            )}
            {website.status === 'maintenance' && canManage && (
                <Attention
                    text={t('website.home.closed_now')}
                    action={t('website.home.reopen')}
                    href={part('status')}
                />
            )}
            {unread > 0 && canManage && (
                <Attention
                    text={t('website.home.unread', { count: String(unread) })}
                    action={t('website.home.read')}
                    href={messages.url(website.id)}
                />
            )}

            {figures && (
                <dl className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    {(
                        [
                            'products',
                            'orders',
                            'open_orders',
                            'coupons',
                        ] as const
                    ).map((key) => (
                        <div
                            key={key}
                            className="bg-card rounded-xl border p-4"
                        >
                            <dt className="text-muted-foreground text-xs">
                                {t(`website.home.figures.${key}`)}
                            </dt>
                            <dd className="tabular mt-1 text-2xl font-semibold">
                                {figures[key].toLocaleString(locale)}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}

            {canManage && done < todo.length && (
                <SectionCard
                    title={t('website.home.ready')}
                    description={t('website.home.ready_count', {
                        done: String(done),
                        total: String(todo.length),
                    })}
                >
                    <div
                        className="bg-muted mb-4 h-2 overflow-hidden rounded-full"
                        aria-hidden="true"
                    >
                        <div
                            className="bg-primary h-full rounded-full"
                            style={{
                                width: `${(done / todo.length) * 100}%`,
                            }}
                        />
                    </div>
                    <ul className="divide-border divide-y">
                        {todo.map((item) => (
                            <li
                                key={item.key}
                                className="flex min-h-12 items-center gap-3 py-1.5"
                            >
                                {item.done ? (
                                    <Check
                                        aria-hidden="true"
                                        className="text-success size-5 shrink-0"
                                    />
                                ) : (
                                    <Circle
                                        aria-hidden="true"
                                        className="text-muted-foreground size-5 shrink-0"
                                    />
                                )}
                                <span
                                    className={
                                        item.done
                                            ? 'text-muted-foreground flex-1 text-sm'
                                            : 'flex-1 text-sm font-medium'
                                    }
                                >
                                    {t(`website.home.todo.${item.key}`)}
                                </span>
                                {item.done ? (
                                    <span className="text-muted-foreground text-xs">
                                        {t('website.home.done')}
                                    </span>
                                ) : (
                                    <Button size="sm" variant="outline" asChild>
                                        <Link href={item.href}>
                                            {t('website.home.todo_go')}
                                        </Link>
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </SectionCard>
            )}

            <div className="bg-card flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border p-4 text-sm">
                <span className="font-medium">
                    {t('website.home.connection')}
                </span>
                <StatusPill
                    tone={websiteHealthTone(website.connection.health)}
                    label={website.connection.health_label}
                />
                <span className="text-muted-foreground text-xs">
                    {t('website.show.last_synced')}:{' '}
                    {website.connection.last_synced_at
                        ? new Date(
                              website.connection.last_synced_at,
                          ).toLocaleString(locale)
                        : t('website.show.never_synced')}
                </span>
            </div>
        </>
    );
}

/** Something waiting for the shopkeeper, and the one button that deals with it. */
function Attention({
    text,
    action,
    href,
}: {
    text: string;
    action: string;
    href: string;
}) {
    return (
        <Notice tone="warning">
            <span className="flex flex-wrap items-center justify-between gap-3">
                <span>{text}</span>
                <Button size="sm" variant="outline" asChild>
                    <Link href={href}>{action}</Link>
                </Button>
            </span>
        </Notice>
    );
}
