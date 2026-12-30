import { Form } from '@inertiajs/react';
import { ListChecks } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, store } from '@/routes/admin/fraud-protection/entries';
import type { Column, Paginator } from '@/types';
import type { ListEntry } from './types';

/**
 * Who may not order and who is always trusted. Numbers and addresses are kept
 * in a form nobody can read back, so a search needs the whole of one.
 */
export default function Lists({
    entries,
    canEdit,
}: {
    entries: Paginator<ListEntry>;
    canEdit: boolean;
}) {
    const { t, locale } = useTranslation();
    const day = (value: string) => new Date(value).toLocaleDateString(locale);

    const effect = (row: ListEntry) => (
        <div className="space-y-1">
            <StatusPill
                tone={row.effect === 'block' ? 'danger' : 'success'}
                label={t(
                    row.effect === 'block'
                        ? 'fraud.lists.blocked'
                        : 'fraud.lists.trusted',
                )}
            />
            {row.expires_at && (
                <div className="text-muted-foreground text-xs">
                    {row.expired
                        ? t('fraud.lists.expired')
                        : t('fraud.lists.until', { date: day(row.expires_at) })}
                </div>
            )}
        </div>
    );
    const who = (row: ListEntry) => (
        <div className="text-sm">
            <div className="font-mono">{row.label}</div>
            <div className="text-muted-foreground text-xs">
                {row.kind_label}
            </div>
        </div>
    );
    const remove = (row: ListEntry) =>
        canEdit && (
            <Form {...destroy.form(row.id)} options={{ preserveScroll: true }}>
                {({ processing }) => (
                    <ConfirmButton
                        type="submit"
                        size="sm"
                        variant="ghost"
                        disabled={processing}
                        confirm={{ title: t('fraud.lists.remove_confirm') }}
                    >
                        {t('fraud.lists.remove')}
                    </ConfirmButton>
                )}
            </Form>
        );

    const columns: Column<ListEntry>[] = [
        { key: 'value', header: t('fraud.lists.columns.value'), cell: who },
        { key: 'list', header: t('fraud.lists.columns.list'), cell: effect },
        {
            key: 'where',
            header: t('fraud.lists.columns.where'),
            cell: (row) => (
                <span className="text-sm">
                    {row.partner ?? t('fraud.lists.everywhere')}
                </span>
            ),
        },
        {
            key: 'reason',
            header: t('fraud.lists.columns.reason'),
            cell: (row) => (
                <span className="block max-w-64 text-sm whitespace-normal">
                    {row.reason ?? '—'}
                </span>
            ),
        },
        {
            key: 'added',
            header: t('fraud.lists.columns.added'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{day(row.added_at)}</div>
                    <div className="text-muted-foreground text-xs">
                        {row.by}
                    </div>
                </div>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: remove,
        },
    ];

    return (
        <div className="space-y-6">
            {canEdit && (
                <EditCard
                    adding
                    title={t('fraud.lists.add')}
                    info={t('fraud.lists.add_hint')}
                >
                    <EditForm
                        {...store.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField
                                        label={t('fraud.lists.effect')}
                                        error={errors.effect}
                                        required
                                    >
                                        {(field) => (
                                            <NativeSelect
                                                {...field}
                                                name="effect"
                                            >
                                                <option value="block">
                                                    {t('fraud.lists.block')}
                                                </option>
                                                <option value="allow">
                                                    {t('fraud.lists.allow')}
                                                </option>
                                            </NativeSelect>
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('fraud.lists.kind')}
                                        error={errors.kind}
                                        required
                                    >
                                        {(field) => (
                                            <NativeSelect
                                                {...field}
                                                name="kind"
                                            >
                                                <option value="mobile">
                                                    {t('fraud.kinds.mobile')}
                                                </option>
                                                <option value="ip">
                                                    {t('fraud.kinds.ip')}
                                                </option>
                                            </NativeSelect>
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('fraud.lists.value')}
                                        error={errors.value}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="value"
                                                maxLength={64}
                                                autoComplete="off"
                                                placeholder="01XXXXXXXXX"
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('fraud.lists.reason')}
                                        error={errors.reason}
                                        className="lg:col-span-2"
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="reason"
                                                maxLength={255}
                                                placeholder={t('reasons.write')}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('fraud.lists.days')}
                                        error={errors.days}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="days"
                                                type="number"
                                                min={1}
                                                max={3650}
                                                placeholder={t(
                                                    'placeholder.always',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                </div>
                                <SubmitButton size="sm" processing={processing}>
                                    {t('fraud.lists.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>
            )}

            <DataTable
                columns={columns}
                paginator={entries}
                rowKey={(row) => row.id}
                caption={t('fraud.tabs.lists')}
                searchPlaceholder={t('common.search.lists')}
                searchHelp={t('fraud.lists.search')}
                onlyReload={['entries', 'search']}
                renderCard={(row) => (
                    <div className="space-y-2">
                        <div className="flex items-start justify-between gap-3">
                            {who(row)}
                            {effect(row)}
                        </div>
                        <div className="flex items-center justify-between gap-3">
                            <span className="text-muted-foreground text-xs">
                                {[
                                    row.partner ?? t('fraud.lists.everywhere'),
                                    row.reason,
                                    day(row.added_at),
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                            {remove(row)}
                        </div>
                    </div>
                )}
                emptyState={
                    <ListEmptyState
                        icon={ListChecks}
                        title={t('fraud.lists.empty')}
                    />
                }
            />
        </div>
    );
}
