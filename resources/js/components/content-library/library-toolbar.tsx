import { useState } from 'react';
import { Search, SlidersHorizontal, X } from '@/components/icons';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { CONTENT_GROUPS } from '@/lib/content-library';

const SORTS = ['latest', 'oldest', 'name', 'name_desc', 'most'];
const PER_PAGE = [25, 50, 100];
const STATUSES = ['published', 'scheduled', 'draft', 'unpublished'];

/**
 * Search, the type and the order in one row, and the rest behind Filters. On a
 * phone only the search stays out; everything else is in the panel.
 */
export default function LibraryToolbar({
    query,
    staff = false,
}: {
    query: ReturnType<typeof useTableQuery>;
    /** Staff also narrow by where a release stands. */
    staff?: boolean;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const { search, setSearch, getFilter, setFilter, clearAll } = query;

    const extra = [
        getFilter('from'),
        getFilter('to'),
        staff ? getFilter('status') : getFilter('new'),
        staff ? getFilter('review') : undefined,
    ].filter(Boolean).length;
    const narrowed = search !== '' || extra > 0 || !!getFilter('group');

    const group = (className?: string) => (
        <NativeSelect
            className={className}
            value={getFilter('group') ?? ''}
            onChange={(event) => setFilter('group', event.target.value)}
            aria-label={t('content_library.filters.type')}
        >
            <option value="">{t('content_library.filters.all_types')}</option>
            {CONTENT_GROUPS.map((one) => (
                <option key={one} value={one}>
                    {t(`content_library.groups.${one}`)}
                </option>
            ))}
        </NativeSelect>
    );

    const sort = (className?: string) => (
        <NativeSelect
            className={className}
            value={getFilter('sort') ?? 'latest'}
            onChange={(event) =>
                setFilter(
                    'sort',
                    event.target.value === 'latest'
                        ? undefined
                        : event.target.value,
                )
            }
            aria-label={t('content_library.sort.label')}
        >
            {SORTS.map((one) => (
                <option key={one} value={one}>
                    {t(`content_library.sort.${one}`)}
                </option>
            ))}
        </NativeSelect>
    );

    const placeholder = t('content_library.partner.search');

    return (
        <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-0 flex-1 basis-48 sm:max-w-md">
                <Search
                    className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2"
                    aria-hidden="true"
                />
                <Input
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder={t('common.search.content')}
                    title={placeholder}
                    aria-label={placeholder}
                    className="pl-8"
                />
            </div>
            {group('hidden w-40 md:block')}
            {sort('hidden w-44 md:block')}
            <Button
                type="button"
                variant={extra > 0 ? 'secondary' : 'outline'}
                onClick={() => setOpen(true)}
            >
                <SlidersHorizontal aria-hidden="true" />
                {t('content_library.filters.more')}
                {extra > 0 && ` (${extra})`}
            </Button>
            {narrowed && (
                <Button type="button" variant="ghost" onClick={clearAll}>
                    <X aria-hidden="true" />
                    {t('content_library.filters.clear')}
                </Button>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent aria-describedby={undefined} className="gap-0">
                    <SheetHeader className="border-b">
                        <SheetTitle>
                            {t('content_library.filters.more')}
                        </SheetTitle>
                    </SheetHeader>
                    <div className="flex-1 space-y-4 overflow-y-auto p-4">
                        <div className="space-y-2 md:hidden">
                            <Label>{t('content_library.filters.type')}</Label>
                            {group()}
                        </div>
                        <div className="space-y-2 md:hidden">
                            <Label>{t('content_library.sort.label')}</Label>
                            {sort()}
                        </div>
                        {staff && (
                            <div className="space-y-2">
                                <Label htmlFor="content-status">
                                    {t('content_library.filters.status')}
                                </Label>
                                <NativeSelect
                                    id="content-status"
                                    value={getFilter('status') ?? ''}
                                    onChange={(event) =>
                                        setFilter('status', event.target.value)
                                    }
                                >
                                    <option value="">
                                        {t(
                                            'content_library.filters.all_statuses',
                                        )}
                                    </option>
                                    {STATUSES.map((one) => (
                                        <option key={one} value={one}>
                                            {t(`content_library.status.${one}`)}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                        )}
                        <div className="grid grid-cols-2 gap-3">
                            {(['from', 'to'] as const).map((edge) => (
                                <div key={edge} className="space-y-2">
                                    <Label htmlFor={`content-${edge}`}>
                                        {t(`content_library.filters.${edge}`)}
                                    </Label>
                                    <DateField
                                        id={`content-${edge}`}
                                        value={getFilter(edge) ?? ''}
                                        onChange={(value) =>
                                            setFilter(edge, value)
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                        <Switch
                            name={staff ? 'review' : 'new'}
                            on={getFilter(staff ? 'review' : 'new') === '1'}
                            onChange={(on) =>
                                setFilter(
                                    staff ? 'review' : 'new',
                                    on ? 1 : undefined,
                                )
                            }
                        />
                        <div className="space-y-2">
                            <Label htmlFor="content-per-page">
                                {t('content_library.filters.per_page')}
                            </Label>
                            <NativeSelect
                                id="content-per-page"
                                value={getFilter('per_page') ?? '25'}
                                onChange={(event) =>
                                    setFilter('per_page', event.target.value)
                                }
                            >
                                {PER_PAGE.map((one) => (
                                    <option key={one} value={one}>
                                        {one}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    </div>
                </SheetContent>
            </Sheet>
        </div>
    );
}

function Switch({
    name,
    on,
    onChange,
}: {
    name: 'new' | 'review';
    on: boolean;
    onChange: (on: boolean) => void;
}) {
    const { t } = useTranslation();
    const label = t(`content_library.filters.${name}`);

    return (
        <div className="flex items-center justify-between gap-3">
            <span className="text-sm font-medium">{label}</span>
            <ToggleSwitch
                checked={on}
                onCheckedChange={onChange}
                label={label}
            />
        </div>
    );
}
