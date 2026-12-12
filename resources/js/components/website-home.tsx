import { Link } from '@inertiajs/react';
import {
    Bell,
    Check,
    Circle,
    CreditCard,
    GalleryHorizontalEnd,
    Info,
    Mail,
    Megaphone,
    PackageSearch,
    Palette,
    Share2,
    ShoppingBag,
    TicketPercent,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { websiteHealthTone } from '@/lib/website';
import { show } from '@/routes/websites';
import { index as coupons } from '@/routes/websites/coupons';
import { index as marketing } from '@/routes/websites/marketing';
import { index as messages } from '@/routes/websites/messages';
import { index as businessOrders } from '@/routes/orders';
import { index as products } from '@/routes/websites/products';
import { edit as settings } from '@/routes/websites/settings';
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
    const section = (name: string) =>
        settings.url(website.id, { query: { section: name } });
    const part = (name: string) =>
        show.url(website.id, { query: { section: name } });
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

    const tasks: { place: string; icon: LucideIcon; href: string }[] = [
        {
            place: 'products',
            icon: PackageSearch,
            href: products.url(website.id),
        },
        {
            place: 'orders',
            icon: ShoppingBag,
            // On the main Orders page, filtered to this website (D68).
            href: businessOrders.url({
                query: { section: 'store', store: `website:${website.id}` },
            }),
        },
        {
            place: 'coupons',
            icon: TicketPercent,
            href: coupons.url(website.id),
        },
        { place: 'design', icon: Palette, href: section('design') },
        { place: 'home', icon: GalleryHorizontalEnd, href: section('home') },
        { place: 'details', icon: Info, href: section('details') },
        { place: 'social', icon: Share2, href: section('social') },
        { place: 'messages', icon: Mail, href: messages.url(website.id) },
        { place: 'notifications', icon: Bell, href: section('notifications') },
        { place: 'checkout', icon: CreditCard, href: section('checkout') },
        {
            place: 'marketing',
            icon: Megaphone,
            href: marketing.url(website.id),
        },
    ];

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

            {canManage && (
                <section aria-labelledby="website-tasks" className="space-y-3">
                    <h2 id="website-tasks" className="font-semibold">
                        {t('website.home.tasks')}
                    </h2>
                    <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {tasks.map(({ place, icon: Icon, href }) => (
                            <li key={place}>
                                <Link
                                    href={href}
                                    className="bg-card hover:border-primary/50 hover:bg-primary/5 flex h-full items-start gap-3 rounded-xl border p-4 transition-colors"
                                >
                                    <span className="bg-primary/10 text-primary grid size-10 shrink-0 place-items-center rounded-lg">
                                        <Icon
                                            aria-hidden="true"
                                            className="size-5"
                                        />
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block text-sm font-semibold">
                                            {t(`website.menu.${place}`)}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {t(`website.menu.help.${place}`)}
                                        </span>
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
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
