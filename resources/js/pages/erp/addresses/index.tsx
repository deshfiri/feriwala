import { MapPin, Pencil, Plus, Trash2 } from '@/components/icons';
import type { DiallingCode } from '@/components/forms/phone-field';
import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import AddressController from '@/actions/App/Http/Controllers/Erp/AddressController';
import ArchiveAddressDialog from '@/components/address-book/archive-address-dialog';
import AddressDialog from '@/components/address-book/address-dialog';
import type { AddressRow } from '@/components/address-book/types';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Column } from '@/types';
import { index } from '@/routes/addresses';
import { areas, districts } from '@/routes/locations';

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

export default function ErpAddressesIndex({
    addresses,
    filters = { search: null, type: null },
    types,
    dialling_codes = [],
    can,
}: {
    /** The addresses the search and type filter leave. */
    addresses: AddressRow[];
    filters?: { search: string | null; type: string | null };
    types: string[];
    dialling_codes?: DiallingCode[];
    can: { create: boolean };
}) {
    const { t, locale } = useTranslation();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<AddressRow | null>(null);
    const [archiving, setArchiving] = useState<AddressRow | null>(null);
    const { setFilter } = useTableQuery({ only: ['addresses', 'filters'] });
    const filtered = Boolean(filters.search || filters.type);
    const active = addresses.filter((address) => address.is_active);

    const place = (address: AddressRow) =>
        [
            address.detailed_address,
            (address.location_snapshot.area ??
                address.location_snapshot.upazila)?.[
                locale === 'bn' ? 'bn' : 'en'
            ],
            address.location_snapshot.district?.[locale === 'bn' ? 'bn' : 'en'],
        ]
            .filter(Boolean)
            .join(', ');

    const contact = (address: AddressRow) => (
        <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-2">
                <span className="truncate font-medium">
                    {address.contact_name}
                </span>
                {address.is_default && (
                    <StatusPill
                        tone="success"
                        label={t('address.status.default')}
                    />
                )}
            </div>
            <div className="text-muted-foreground text-xs">
                {address.contact_mobile}
            </div>
        </div>
    );

    const actions = (address: AddressRow) => (
        <div className="flex flex-wrap items-center justify-end gap-2">
            <Button
                variant="outline"
                size="sm"
                onClick={() => setEditing(address)}
            >
                <Pencil aria-hidden="true" />
                {t('address.actions.edit')}
            </Button>

            {!address.is_default && (
                <Form
                    {...AddressController.setDefault.form(address.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="outline"
                            size="sm"
                            disabled={processing}
                        >
                            {t('address.actions.set_default')}
                        </Button>
                    )}
                </Form>
            )}

            <Button
                variant="ghost"
                size="sm"
                className="text-danger hover:text-danger"
                onClick={() => setArchiving(address)}
                data-test="address-delete"
            >
                <Trash2 aria-hidden="true" />
                {t('address.actions.delete')}
            </Button>
        </div>
    );

    const columns: Column<AddressRow>[] = [
        {
            key: 'contact',
            header: t('address.columns.contact'),
            priority: 'primary',
            cell: contact,
        },
        {
            key: 'type',
            header: t('address.columns.type'),
            cell: (address) => (
                <span className="bg-muted inline-block rounded-full px-2.5 py-0.5 text-xs whitespace-nowrap">
                    {t(`address.types.${address.type}`)}
                </span>
            ),
        },
        {
            key: 'address',
            header: t('address.columns.address'),
            priority: 'primary',
            cell: (address) => (
                <span className="text-muted-foreground text-sm">
                    {place(address)}
                </span>
            ),
        },
        {
            key: 'actions',
            header: t('address.actions.edit'),
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    return (
        <>
            <Head title={t('address.client.title')} />

            <PageContainer>
                <PageHeader
                    title={t('address.client.title')}
                    description={t('address.client.description')}
                    actions={
                        can.create && (
                            <Button size="sm" onClick={() => setCreating(true)}>
                                <Plus aria-hidden="true" />
                                {t('address.actions.add')}
                            </Button>
                        )
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={{
                        data: active,
                        current_page: 1,
                        last_page: 1,
                        per_page: Math.max(active.length, 1),
                        from: active.length > 0 ? 1 : null,
                        to: active.length > 0 ? active.length : null,
                        total: active.length,
                    }}
                    rowKey={(address) => address.id}
                    caption={t('address.client.title')}
                    searchPlaceholder={t('common.search.addresses')}
                    searchHelp={t('address.client.search')}
                    onlyReload={['addresses', 'filters']}
                    activeFilters={filters.type ? 1 : 0}
                    filters={
                        <NativeSelect
                            size="sm"
                            aria-label={t('address.columns.type')}
                            value={filters.type ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'type',
                                    event.target.value || undefined,
                                )
                            }
                            className="w-auto min-w-36"
                            data-test="address-type-filter"
                        >
                            <option value="">
                                {t('address.client.all_types')}
                            </option>
                            {types.map((type) => (
                                <option key={type} value={type}>
                                    {t(`address.types.${type}`)}
                                </option>
                            ))}
                        </NativeSelect>
                    }
                    renderCard={(address) => (
                        <div className="space-y-2">
                            {contact(address)}
                            <p className="text-muted-foreground text-xs">
                                {t(`address.types.${address.type}`)} ·{' '}
                                {place(address)}
                            </p>
                            {actions(address)}
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={MapPin}
                            title={t(
                                filtered
                                    ? 'address.client.no_match'
                                    : 'address.client.empty_title',
                            )}
                            description={t(
                                filtered
                                    ? 'common.table.no_results'
                                    : 'address.client.empty_description',
                            )}
                            action={
                                !filtered && can.create ? (
                                    <Button onClick={() => setCreating(true)}>
                                        <Plus aria-hidden="true" />
                                        {t('address.actions.add')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    }
                />
            </PageContainer>

            <AddressDialog
                open={creating}
                onOpenChange={setCreating}
                types={types}
                diallingCodes={dialling_codes}
                form={AddressController.store.form()}
                districtsUrl={districtsUrl}
                areasUrl={areasUrl}
            />

            {editing && (
                <AddressDialog
                    key={editing.id}
                    open={editing !== null}
                    onOpenChange={(open) => {
                        if (!open) setEditing(null);
                    }}
                    types={types}
                    diallingCodes={dialling_codes}
                    address={editing}
                    form={AddressController.update.form(editing.id)}
                    districtsUrl={districtsUrl}
                    areasUrl={areasUrl}
                />
            )}

            <ArchiveAddressDialog
                open={archiving !== null}
                onOpenChange={(open) => {
                    if (!open) setArchiving(null);
                }}
                address={archiving}
                form={
                    archiving
                        ? AddressController.destroy.form(archiving.id)
                        : null
                }
                confirmKey="address.delete_confirm"
                actionKey="address.actions.delete"
            />
        </>
    );
}

ErpAddressesIndex.layout = {
    breadcrumbs: [{ title: 'nav.addresses', href: index() }],
};
