import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { Mail, Phone } from 'lucide-react';
import ConfirmButton from '@/components/confirm/confirm-button';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import AdminWebsiteContactMessageController from '@/actions/App/Http/Controllers/Admin/WebsiteContactMessageController';
import WebsiteContactMessageController from '@/actions/App/Http/Controllers/Erp/WebsiteContactMessageController';
import {
    index as adminWebsitesIndex,
    show as adminWebsiteShow,
} from '@/routes/admin/websites';
import { index as websitesIndex } from '@/routes/websites';
import type { WebsiteContactMessageRow, WebsiteSummary } from '@/types/website';

type Props = {
    /** Whose screen this is; platform staff arrive on the admin routes. */
    scope?: 'partner' | 'admin';
    website: WebsiteSummary;
    messages: {
        data: WebsiteContactMessageRow[];
        current_page: number;
        last_page: number;
        total: number;
    };
    unread: number;
};

/**
 * Messages customers left on the storefront's contact page.
 *
 * The storefront hands each one to Banij; this is where the shop reads them.
 * Answering is by email, to the address the customer gave.
 */
export default function WebsiteMessages({
    scope = 'partner',
    website,
    messages,
    unread,
}: Props) {
    const { t } = useTranslation();
    const admin = scope === 'admin';
    const api = admin
        ? AdminWebsiteContactMessageController
        : WebsiteContactMessageController;
    const pageUrl = (page: number) =>
        `${api.index.url(website.id)}?page=${page}`;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    return (
        <>
            <Head title={t('website.messages.title')} />

            <WebsiteWorkspace
                website={{ ...website, unread_messages: unread }}
                scope={scope}
                current="messages"
            >
                <PageHeader
                    title={t('website.messages.title')}
                    description={t('website.messages.subtitle')}
                    actions={
                        unread > 0 ? (
                            <StatusPill
                                tone="info"
                                label={t('website.messages.unread', {
                                    count: String(unread),
                                })}
                            />
                        ) : undefined
                    }
                />

                {messages.data.length === 0 ? (
                    <EmptyState
                        icon={Mail}
                        title={t('website.messages.empty')}
                        description={t('website.messages.empty_help')}
                    />
                ) : (
                    <div className="space-y-3">
                        {messages.data.map((message) => (
                            <SectionCard
                                key={message.id}
                                title={message.subject}
                                description={`${message.name} · ${new Date(message.received_at).toLocaleString()}`}
                                actions={
                                    !message.read ? (
                                        <StatusPill
                                            tone="info"
                                            label={t('website.messages.new')}
                                        />
                                    ) : undefined
                                }
                            >
                                <p className="text-sm whitespace-pre-line">
                                    {message.message}
                                </p>

                                <div className="text-muted-foreground mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                                    <span>{message.email}</span>
                                    {message.phone && (
                                        <span>{message.phone}</span>
                                    )}
                                    {message.emailed && (
                                        <span>
                                            {t('website.messages.emailed')}
                                        </span>
                                    )}
                                </div>

                                <div className="mt-4 flex flex-wrap items-center gap-2">
                                    <Button size="sm" asChild>
                                        <a
                                            href={`mailto:${message.email}?subject=${encodeURIComponent(`Re: ${message.subject}`)}`}
                                        >
                                            <Mail aria-hidden="true" />
                                            {t('website.messages.reply')}
                                        </a>
                                    </Button>
                                    {message.phone && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            asChild
                                        >
                                            <a href={`tel:${message.phone}`}>
                                                <Phone aria-hidden="true" />
                                                {t('website.messages.call')}
                                            </a>
                                        </Button>
                                    )}

                                    <Form
                                        {...api.update.form({
                                            website: website.id,
                                            message: message.id,
                                        })}
                                        options={{ preserveScroll: true }}
                                        transform={(data) => ({
                                            ...data,
                                            read: message.read ? 0 : 1,
                                        })}
                                    >
                                        {({ processing }) => (
                                            <Button
                                                type="submit"
                                                size="sm"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                {message.read
                                                    ? t(
                                                          'website.messages.mark_unread',
                                                      )
                                                    : t(
                                                          'website.messages.mark_read',
                                                      )}
                                            </Button>
                                        )}
                                    </Form>

                                    <Form
                                        {...api.destroy.form({
                                            website: website.id,
                                            message: message.id,
                                        })}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <ConfirmButton
                                                type="submit"
                                                size="sm"
                                                variant="ghost"
                                                disabled={processing}
                                            >
                                                {t('website.messages.remove')}
                                            </ConfirmButton>
                                        )}
                                    </Form>
                                </div>
                            </SectionCard>
                        ))}

                        {messages.last_page > 1 && (
                            <nav className="flex justify-between gap-2">
                                {messages.current_page > 1 ? (
                                    <Button size="sm" variant="outline" asChild>
                                        <Link
                                            href={pageUrl(
                                                messages.current_page - 1,
                                            )}
                                        >
                                            {t('website.messages.previous')}
                                        </Link>
                                    </Button>
                                ) : (
                                    <span />
                                )}
                                {messages.current_page < messages.last_page && (
                                    <Button size="sm" variant="outline" asChild>
                                        <Link
                                            href={pageUrl(
                                                messages.current_page + 1,
                                            )}
                                        >
                                            {t('website.messages.next')}
                                        </Link>
                                    </Button>
                                )}
                            </nav>
                        )}
                    </div>
                )}

                {admin && (
                    <Button size="sm" variant="ghost" asChild>
                        <Link href={adminWebsiteShow(website.id)}>
                            {website.name}
                        </Link>
                    </Button>
                )}
            </WebsiteWorkspace>
        </>
    );
}

WebsiteMessages.layout = {
    breadcrumbs: [
        {
            title: 'nav.websites',
            href: websitesIndex(),
        },
    ],
};
