import { Link } from '@inertiajs/react';
import { Receipt, ReceiptText } from 'lucide-react';
import type { ReactNode } from 'react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Input } from '@/components/ui/input';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { index as invoices } from '@/routes/subscription/invoices';
import { index as receipts } from '@/routes/subscription/receipts';

/** What both lists narrow by, as the server read it back. */
export type DocumentFilters = {
    search: string | null;
    status: string | null;
    from: string | null;
    to: string | null;
};

/**
 * Invoices and receipts, one page (D68): what was billed, and proof of what
 * was paid, side by side as two tabs. Each tab keeps its own address, so a
 * link to either still opens it.
 */
export function FinanceDocumentsFrame({
    current,
    children,
}: {
    current: 'invoices' | 'receipts';
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const opening = useOpeningPath();
    const tabs = [
        { key: 'invoices', href: invoices.url(), icon: Receipt },
        { key: 'receipts', href: receipts.url(), icon: ReceiptText },
    ] as const;
    const lit = tabs.find(({ href }) => href === opening)?.key ?? current;

    return (
        <PageContainer>
            <PageHeader
                stays="documents-heading"
                title={t('package.documents.title')}
                description={t('package.documents.description')}
            />

            <nav
                data-stays="documents-tabs"
                aria-label={t('package.documents.title')}
                className="bg-muted inline-flex w-fit flex-wrap gap-1 rounded-lg p-1"
            >
                {tabs.map(({ key, href, icon: Icon }) => (
                    <Link
                        key={key}
                        href={href}
                        prefetch
                        cacheFor="5s"
                        aria-current={key === lit ? 'page' : undefined}
                        data-test={`documents-tab-${key}`}
                        className={cn(
                            'focus-visible:ring-ring flex items-center gap-2 rounded-md px-3 py-1.5 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                            key === lit
                                ? 'bg-background text-foreground font-medium shadow-sm'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <Icon aria-hidden="true" className="size-4" />
                        {t(`package.documents.tabs.${key}`)}
                    </Link>
                ))}
            </nav>

            {children}
        </PageContainer>
    );
}

/** The date range both lists share, beside their own filters. */
export function DocumentDateRange({
    filters,
    setFilter,
}: {
    filters: DocumentFilters;
    setFilter: (key: string, value: string | undefined) => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            {(['from', 'to'] as const).map((key) => (
                <label
                    key={key}
                    className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1"
                >
                    <span className="text-muted-foreground">
                        {t(`package.documents.${key}`)}
                    </span>
                    <Input
                        type="date"
                        className="h-9 w-full md:w-40"
                        value={filters[key] ?? ''}
                        onChange={(event) =>
                            setFilter(key, event.target.value || undefined)
                        }
                        data-test={`documents-${key}`}
                    />
                </label>
            ))}
        </>
    );
}
