import { router } from '@inertiajs/react';
import { useState } from 'react';
import { MonitorSmartphone } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import Notice from '@/components/notice';
import ToggleSwitch from '@/components/toggle-switch';
import { useTranslation } from '@/hooks/use-translation';
import { update } from '@/routes/admin/fraud-protection/websites';
import type { Column, Paginator } from '@/types';
import type { FraudProtectionProps, WebsiteRow } from './types';

/**
 * Which websites ask a cash-on-delivery customer for the SMS code: the same
 * switch as on each website's own settings, all in one list.
 */
export default function WebsiteCodes({
    websites,
    verification,
    canEdit,
}: {
    websites: Paginator<WebsiteRow>;
    verification: FraudProtectionProps['verification'];
    canEdit: boolean;
}) {
    const { t } = useTranslation();
    const [saving, setSaving] = useState<string | null>(null);

    const toggle = (row: WebsiteRow, enabled: boolean) =>
        router.put(
            update(row.id),
            { enabled },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(row.id),
                onFinish: () => setSaving(null),
            },
        );

    const name = (row: WebsiteRow) => (
        <div className="text-sm">
            <div className="font-medium">{row.name}</div>
            <div className="text-muted-foreground text-xs">{row.partner}</div>
        </div>
    );
    const code = (row: WebsiteRow) => (
        <ToggleSwitch
            checked={row.asks_code}
            onCheckedChange={(enabled) => toggle(row, enabled)}
            label={`${row.name}: ${t('fraud.websites.column')}`}
            disabled={!canEdit || row.locked}
            busy={saving === row.id}
        />
    );

    const columns: Column<WebsiteRow>[] = [
        {
            key: 'name',
            header: t('fraud.orders.columns.shop'),
            cell: name,
        },
        {
            key: 'code',
            header: t('fraud.websites.column'),
            align: 'end',
            alwaysVisible: true,
            cell: code,
        },
    ];

    return (
        <div className="space-y-4">
            {(verification.required_everywhere ||
                verification.off_everywhere) && (
                <Notice tone="info">
                    {t(
                        verification.required_everywhere
                            ? 'fraud.websites.required_everywhere'
                            : 'fraud.websites.off_everywhere',
                    )}
                </Notice>
            )}

            <DataTable
                columns={columns}
                paginator={websites}
                rowKey={(row) => row.id}
                caption={t('fraud.tabs.websites')}
                searchPlaceholder={t('common.search.websites')}
                onlyReload={['websites', 'search']}
                renderCard={(row) => (
                    <div className="flex items-center justify-between gap-3">
                        {name(row)}
                        {code(row)}
                    </div>
                )}
                emptyState={
                    <ListEmptyState
                        icon={MonitorSmartphone}
                        title={t('fraud.websites.empty')}
                    />
                }
            />
        </div>
    );
}
