import { Form, Head, Link, router } from '@inertiajs/react';
import { Bell, Check } from '@/components/icons';
import SubmitButton from '@/components/forms/submit-button';
import { Button } from '@/components/ui/button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { read, readOne } from '@/routes/supplier/notifications';

type Item = {
    id: string;
    title: string;
    description: string;
    note: string | null;
    /** The Supplier's own screen to act on it, or null for plain news. */
    href: string | null;
    read: boolean;
    created_at: string;
};

/**
 * The wording arrives already translated: event names contain dots, which the
 * browser-side `t()` would split on, so the server resolves them (see
 * `SupplierLifecycleNotification::line()`).
 */
export default function SupplierNotifications({
    notifications,
}: {
    notifications: Item[];
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('supplier.notifications.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.notifications.title')}
                    actions={
                        notifications.some((item) => !item.read) && (
                            <Form
                                {...read.form()}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <SubmitButton
                                        processing={processing}
                                        variant="outline"
                                        size="sm"
                                    >
                                        {t('supplier.notifications.mark_read')}
                                    </SubmitButton>
                                )}
                            </Form>
                        )
                    }
                />

                {notifications.length === 0 ? (
                    <SectionCard>
                        <EmptyState
                            icon={Bell}
                            title={t('supplier.notifications.empty_title')}
                            description={t(
                                'supplier.notifications.empty_description',
                            )}
                        />
                    </SectionCard>
                ) : (
                    <SectionCard>
                        <PagedList items={notifications} pageKey="page" bleed>
                            {(rows) => (
                                <ul className="divide-border divide-y">
                                    {rows.map((item) => (
                                        <li
                                            key={item.id}
                                            className="space-y-1 py-3 first:pt-0 last:pb-0"
                                        >
                                            {/* On a phone the time goes under the
                                        title instead of wrapping beside it. */}
                                            <div className="flex flex-col gap-0.5 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:gap-2">
                                                <span
                                                    className={
                                                        item.read
                                                            ? 'text-sm'
                                                            : 'text-sm font-semibold'
                                                    }
                                                >
                                                    {item.title}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    {new Date(
                                                        item.created_at,
                                                    ).toLocaleString(locale)}
                                                </span>
                                            </div>
                                            <p className="text-muted-foreground text-sm">
                                                {item.note ?? item.description}
                                            </p>
                                            {item.href && (
                                                <Link
                                                    href={item.href}
                                                    className="text-brand block text-xs font-medium hover:underline"
                                                >
                                                    {t(
                                                        'nav.notifications.view',
                                                    )}
                                                </Link>
                                            )}
                                            {!item.read && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="text-muted-foreground -ml-2 h-7 gap-1 px-2 text-xs max-sm:h-9"
                                                    onClick={() =>
                                                        router.post(
                                                            readOne.url(
                                                                item.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <Check
                                                        aria-hidden="true"
                                                        className="size-3.5"
                                                    />
                                                    {t(
                                                        'nav.notifications.mark_read',
                                                    )}
                                                </Button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </PagedList>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}
