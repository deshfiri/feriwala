import { Form, Head, Link, setLayoutProps } from '@inertiajs/react';
import { Mail, Phone } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import AdminWebsiteContactMessageController from '@/actions/App/Http/Controllers/Admin/WebsiteContactMessageController';
import WebsiteContactMessageController from '@/actions/App/Http/Controllers/Erp/WebsiteContactMessageController';
import {
    index as adminWebsitesIndex,
    show as adminWebsiteShow,
} from '@/routes/admin/websites';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { Column, Paginator } from '@/types';
import type { WebsiteContactMessageRow, WebsiteSummary } from '@/types/website';

type Props = {
    /** Whose screen this is; platform staff arrive on the admin routes. */
    scope?: 'partner' | 'admin';
    website: WebsiteSummary;
    messages: Paginator<WebsiteContactMessageRow>;
    filters: { search: string | null; status: string | null };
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
    filters,
    unread,
}: Props) {
    const { t } = useTranslation();
    const admin = scope === 'admin';
    const api = admin
        ? AdminWebsiteContactMessageController
        : WebsiteContactMessageController;

    const { setFilter } = useTableQuery({
        only: ['messages', 'filters', 'unread'],
    });
    const filtered = Boolean(filters.search || filters.status);
    const received = (message: WebsiteContactMessageRow) =>
        new Date(message.received_at).toLocaleString();

    const fromCell = (message: WebsiteContactMessageRow) => (
        <div className="min-w-0">
            <p className="truncate font-medium">{message.name}</p>
            <p className="text-muted-foreground truncate text-xs">
                {message.email}
            </p>
            {message.phone && (
                <p className="text-muted-foreground text-xs">{message.phone}</p>
            )}
        </div>
    );

    const messageCell = (message: WebsiteContactMessageRow) => (
        <div className="max-w-xl min-w-0">
            <p className="font-medium">{message.subject}</p>
            <p className="text-muted-foreground mt-0.5 text-sm whitespace-pre-line">
                {message.message}
            </p>
            {message.emailed && (
                <p className="text-muted-foreground mt-1 text-xs">
                    {t('website.messages.emailed')}
                </p>
            )}
        </div>
    );

    const statusCell = (message: WebsiteContactMessageRow) =>
        message.read ? (
            <StatusPill
                tone="neutral"
                label={t('website.messages.read_state')}
            />
        ) : (
            <StatusPill tone="info" label={t('website.messages.new')} />
        );

    // On a phone's card the buttons fill each line they take, instead of
    // gathering at its right edge.
    const actionsCell = (message: WebsiteContactMessageRow) => (
        <div className="flex flex-wrap items-center justify-end gap-2 max-md:grid max-md:grid-cols-2 max-md:[&_form>*]:w-full max-md:[&>[data-slot=button]]:w-full">
            <Button
                size="sm"
                asChild
                className={message.phone ? undefined : 'max-md:col-span-2'}
            >
                <a
                    href={`mailto:${message.email}?subject=${encodeURIComponent(`Re: ${message.subject}`)}`}
                >
                    <Mail aria-hidden="true" />
                    {t('website.messages.reply')}
                </a>
            </Button>
            {message.phone && (
                <Button size="sm" variant="outline" asChild>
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
                            ? t('website.messages.mark_unread')
                            : t('website.messages.mark_read')}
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
    );

    const columns: Column<WebsiteContactMessageRow>[] = [
        {
            key: 'from',
            header: t('website.messages.column_from'),
            priority: 'primary',
            cell: fromCell,
        },
        {
            key: 'message',
            header: t('website.messages.column_message'),
            priority: 'primary',
            cell: messageCell,
        },
        {
            key: 'received',
            header: t('website.messages.column_received'),
            cell: (message) => (
                <span className="text-muted-foreground whitespace-nowrap">
                    {received(message)}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('website.messages.column_status'),
            cell: statusCell,
        },
        {
            key: 'actions',
            header: t('website.messages.reply'),
            alwaysVisible: true,
            align: 'end',
            cell: actionsCell,
        },
    ];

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

                <DataTable
                    columns={columns}
                    paginator={messages}
                    rowKey={(message) => message.id}
                    caption={t('website.messages.title')}
                    searchPlaceholder={t('common.search.messages')}
                    searchHelp={t('website.messages.search')}
                    onlyReload={['messages', 'filters', 'unread']}
                    activeFilters={filters.status ? 1 : 0}
                    filters={
                        <NativeSelect
                            size="sm"
                            aria-label={t('website.messages.column_status')}
                            value={filters.status ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'status',
                                    event.target.value || undefined,
                                )
                            }
                            className="w-auto min-w-36"
                            data-test="message-status-filter"
                        >
                            <option value="">
                                {t('website.messages.all_statuses')}
                            </option>
                            <option value="unread">
                                {t('website.messages.unread_only')}
                            </option>
                            <option value="read">
                                {t('website.messages.read_only')}
                            </option>
                        </NativeSelect>
                    }
                    renderCard={(message) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-2">
                                {fromCell(message)}
                                {statusCell(message)}
                            </div>
                            {messageCell(message)}
                            <p className="text-muted-foreground text-xs">
                                {received(message)}
                            </p>
                            {actionsCell(message)}
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={Mail}
                            title={t(
                                filtered
                                    ? 'website.messages.no_match'
                                    : 'website.messages.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'common.table.no_results'
                                    : 'website.messages.empty_help',
                            )}
                        />
                    }
                />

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
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
