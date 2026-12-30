import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Bug, ChevronDown } from '@/components/icons';
import TablePagination from '@/components/data-table/table-pagination';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { index } from '@/routes/admin/error-reports';
import type { Paginator } from '@/types';

type Report = {
    reference: string;
    status: number;
    exception: string;
    message: string | null;
    location: string | null;
    trace: string | null;
    method: string | null;
    url: string | null;
    route: string | null;
    user: { name: string; email: string } | null;
    ip: string | null;
    created_at: string;
};

type Props = {
    reports: Paginator<Report>;
    filters: { search: string };
};

/**
 * Admin → Error reports: what went wrong behind each error reference a
 * person was shown. Search by the reference they read out.
 */
export default function ErrorReports({ reports }: Props) {
    const { t, locale } = useTranslation();
    const { search, setSearch, goToPage } = useTableQuery({
        only: ['reports', 'filters'],
    });
    const [open, setOpen] = useState<string | null>(null);

    const when = (iso: string) =>
        new Date(iso).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'medium',
        });

    return (
        <>
            <Head title={t('errors.reports.title')} />

            <PageContainer>
                <PageHeader
                    title={t('errors.reports.title')}
                    description={t('errors.reports.description')}
                />

                <SectionCard contentClassName="p-0">
                    <div className="border-b p-4">
                        <Input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={t('common.search.reports')}
                            title={t('errors.reports.search')}
                            aria-label={t('errors.reports.search')}
                            className="max-w-sm"
                        />
                    </div>

                    {reports.data.length === 0 ? (
                        <EmptyState
                            icon={Bug}
                            title={t(
                                search !== ''
                                    ? 'errors.reports.no_matches'
                                    : 'errors.reports.empty',
                            )}
                            className="py-12"
                        />
                    ) : (
                        <ul className="divide-y">
                            {reports.data.map((report) => {
                                const expanded = open === report.reference;

                                return (
                                    <li key={report.reference}>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setOpen(
                                                    expanded
                                                        ? null
                                                        : report.reference,
                                                )
                                            }
                                            aria-expanded={expanded}
                                            className="hover:bg-muted/40 flex w-full items-start gap-3 px-4 py-3 text-left"
                                        >
                                            <StatusPill
                                                tone={
                                                    report.status >= 500
                                                        ? 'danger'
                                                        : 'warning'
                                                }
                                                label={String(report.status)}
                                            />
                                            <div className="grid min-w-0 flex-1 gap-0.5">
                                                <p className="flex flex-wrap items-center gap-x-2 text-sm font-medium">
                                                    <code className="font-mono">
                                                        {report.reference}
                                                    </code>
                                                    <span className="text-muted-foreground truncate font-normal">
                                                        {report.exception
                                                            .split('\\')
                                                            .pop()}
                                                    </span>
                                                </p>
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {[
                                                        when(report.created_at),
                                                        report.method &&
                                                        report.url
                                                            ? `${report.method} ${report.url}`
                                                            : null,
                                                        report.user?.name,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </p>
                                            </div>
                                            <ChevronDown
                                                className={cn(
                                                    'text-muted-foreground mt-1 size-4 shrink-0 transition-transform',
                                                    expanded && 'rotate-180',
                                                )}
                                                aria-hidden="true"
                                            />
                                        </button>

                                        {expanded && (
                                            <dl className="bg-muted/30 grid gap-3 border-t px-4 py-4 text-sm sm:grid-cols-[10rem_minmax(0,1fr)]">
                                                {(
                                                    [
                                                        [
                                                            'exception',
                                                            report.exception,
                                                        ],
                                                        [
                                                            'message',
                                                            report.message,
                                                        ],
                                                        [
                                                            'location',
                                                            report.location,
                                                        ],
                                                        ['route', report.route],
                                                        ['url', report.url],
                                                        [
                                                            'user',
                                                            report.user
                                                                ? `${report.user.name} (${report.user.email})`
                                                                : null,
                                                        ],
                                                        ['ip', report.ip],
                                                    ] as const
                                                )
                                                    .filter(
                                                        ([, value]) => value,
                                                    )
                                                    .map(([key, value]) => (
                                                        <div
                                                            key={key}
                                                            className="contents"
                                                        >
                                                            <dt className="text-muted-foreground text-xs font-medium">
                                                                {t(
                                                                    `errors.reports.fields.${key}`,
                                                                )}
                                                            </dt>
                                                            <dd className="font-mono text-xs break-all">
                                                                {value}
                                                            </dd>
                                                        </div>
                                                    ))}
                                                {report.trace && (
                                                    <div className="sm:col-span-2">
                                                        <dt className="text-muted-foreground mb-1 text-xs font-medium">
                                                            {t(
                                                                'errors.reports.fields.trace',
                                                            )}
                                                        </dt>
                                                        <dd>
                                                            <pre className="bg-background max-h-80 overflow-auto rounded-md border p-3 font-mono text-[11px] leading-relaxed whitespace-pre">
                                                                {report.trace}
                                                            </pre>
                                                        </dd>
                                                    </div>
                                                )}
                                            </dl>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    {reports.last_page > 1 && (
                        <div className="border-t p-4">
                            <TablePagination
                                paginator={reports}
                                onPageChange={goToPage}
                            />
                        </div>
                    )}
                </SectionCard>
            </PageContainer>
        </>
    );
}

ErrorReports.layout = {
    breadcrumbs: [{ title: 'errors.reports.title', href: index() }],
};
