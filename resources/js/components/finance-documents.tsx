import type { ReactNode } from 'react';
import { CircleCheck, Clock, ReceiptText } from '@/components/icons';
import ListBoard, { BoardSections, BoardTiles } from '@/components/list-board';
import DateField from '@/components/forms/date-field';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index as invoices } from '@/routes/subscription/invoices';
import { index as receipts } from '@/routes/subscription/receipts';

/** What both lists narrow by, as the server read it back. */
export type DocumentFilters = {
    search: string | null;
    status: string | null;
    from: string | null;
    to: string | null;
};

/** The figures at the top of both tabs, from the server. */
export type BillingFigures = {
    awaiting: Money;
    paid: Money;
    invoices: number;
};

/**
 * Invoices and receipts, one page (D68): what was billed, and proof of what
 * was paid, side by side as two tabs. Each tab keeps its own address, so a
 * link to either still opens it. Above the tabs, the same three figures on
 * both, in Banij's figure cards (owner, 2026-12-18).
 */
export function FinanceDocumentsFrame({
    current,
    figures,
    states,
    counts,
    status,
    onStatus,
    children,
}: {
    current: 'invoices' | 'receipts';
    figures: BillingFigures;
    /** What this list can be narrowed to, after "All": each state and its name. */
    states: { value: string; label: string }[];
    /** How many documents each holds under the other filters, `all` included. */
    counts: Record<string, number>;
    status: string | null;
    onStatus: (status: string | undefined) => void;
    /** The list itself, with the tabs and states at the top of its card. */
    children: (board: ReactNode) => ReactNode;
}) {
    const { t, locale } = useTranslation();
    const opening = useOpeningPath();
    const tabs = [
        { key: 'invoices', href: invoices.url() },
        { key: 'receipts', href: receipts.url() },
    ] as const;
    const lit = tabs.find(({ href }) => href === opening)?.key ?? current;

    return (
        <PageContainer>
            <PageHeader
                stays="documents-heading"
                title={t('package.documents.title')}
                description={t('package.documents.description')}
            />

            <StatCardGrid className="lg:grid-cols-3">
                <StatCard
                    label={t('package.documents.figures.awaiting')}
                    icon={Clock}
                    tone="warning"
                    value={
                        <MoneyAmount amount={figures.awaiting} size="inherit" />
                    }
                />
                <StatCard
                    label={t('package.documents.figures.paid')}
                    icon={CircleCheck}
                    tone="success"
                    value={<MoneyAmount amount={figures.paid} size="inherit" />}
                />
                <StatCard
                    label={t('package.documents.figures.invoices')}
                    icon={ReceiptText}
                    tone="info"
                    value={figures.invoices.toLocaleString(locale)}
                />
            </StatCardGrid>

            {children(
                <ListBoard>
                    <BoardSections
                        data-stays="documents-tabs"
                        kind="nav"
                        label={t('package.documents.title')}
                        items={tabs.map(({ key, href }) => ({
                            key,
                            label: t(`package.documents.tabs.${key}`),
                            active: key === lit,
                            href,
                            prefetch: true,
                            test: `documents-tab-${key}`,
                        }))}
                    />
                    <BoardTiles
                        label={t('package.invoices.status')}
                        items={[
                            { value: 'all', label: t('package.documents.all') },
                            ...states,
                        ].map(({ value, label }) => ({
                            key: value,
                            label,
                            count: counts[value] ?? 0,
                            active: value === (status ?? 'all'),
                            onSelect: () =>
                                onStatus(value === 'all' ? undefined : value),
                            test: `documents-state-${value}`,
                        }))}
                    />
                </ListBoard>,
            )}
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
                    <DateField
                        className="w-full md:w-40"
                        value={filters[key] ?? ''}
                        onChange={(value) => setFilter(key, value || undefined)}
                        data-test={`documents-${key}`}
                    />
                </label>
            ))}
        </>
    );
}
