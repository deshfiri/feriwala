import { Form, Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    Check,
    KeyRound,
    LayoutGrid,
    Minus,
    Pencil,
    Search,
    ShieldCheck,
    Users,
} from '@/components/icons';
import InputError from '@/components/input-error';
import ReasonDialog from '@/components/forms/reason-dialog';
import ReasonTextarea from '@/components/forms/reason-textarea';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTranslation } from '@/hooks/use-translation';
import { matchesSearch } from '@/lib/search';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import RolesController from '@/actions/App/Http/Controllers/Admin/RolesController';
import { index as rolesIndex } from '@/routes/admin/roles';

type RoleSummary = {
    key: string;
    label: string;
    type: 'system' | 'custom';
    description?: string | null;
    is_protected: boolean;
    is_archived: boolean;
    is_customized: boolean;
    requires_two_factor: boolean;
    permission_count: number;
    holder_count: number;
};

type PermissionGroup = {
    module: string;
    actions: string[];
};

type PermissionOption = { name: string; label: string };
type EditablePermissionGroup = {
    module: string;
    permissions: PermissionOption[];
};

type Holder = {
    public_id: string;
    name: string;
    email: string;
    identity_status_label: string;
    identity_status_tone: StatusTone;
};

type Props = {
    role: RoleSummary;
    permissionGroups: PermissionGroup[];
    holders: Holder[];
    editablePermissionGroups?: EditablePermissionGroup[] | null;
    assignedPermissionNames?: string[] | null;
    can: { manage: boolean; clone: boolean; customize: boolean };
};

/** One module as the page shows it: every permission, and whether the role has it. */
type ModuleView = {
    module: string;
    permissions: { key: string; label: string; allowed: boolean }[];
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One role (Roles & permissions), in Banij's own layout (D105): its figures in
 * four cards, what it may do as plain text — every permission when the
 * catalogue is known, with a search and "Allowed / All" — and changes made in a
 * panel with Save and Cancel, never by ticking boxes on the page.
 *
 * A custom role's permissions, name and description are changed by those who
 * manage roles; a fixed role's permissions only by a Super Admin, who may also
 * reset them to the platform default.
 */
export default function RoleShow({
    role,
    permissionGroups,
    holders,
    editablePermissionGroups,
    assignedPermissionNames,
    can,
}: Props) {
    const { t } = useTranslation();
    const [cloning, setCloning] = useState(false);
    const [archiving, setArchiving] = useState(false);
    const [resetting, setResetting] = useState(false);
    const [editingPermissions, setEditingPermissions] = useState(false);
    const [editingDetails, setEditingDetails] = useState(false);

    const assigned = useMemo(
        () => new Set(assignedPermissionNames ?? []),
        [assignedPermissionNames],
    );

    // Every permission, allowed or not, when the catalogue came with the page;
    // otherwise only what the role is allowed.
    const modules: ModuleView[] = useMemo(
        () =>
            editablePermissionGroups && assignedPermissionNames
                ? editablePermissionGroups.map((group) => ({
                      module: group.module,
                      permissions: group.permissions.map((permission) => ({
                          key: permission.name,
                          label: permission.label,
                          allowed: assigned.has(permission.name),
                      })),
                  }))
                : permissionGroups.map((group) => ({
                      module: group.module,
                      permissions: group.actions.map((action) => ({
                          key: `${group.module}.${action}`,
                          label: action,
                          allowed: true,
                      })),
                  })),
        [
            editablePermissionGroups,
            assignedPermissionNames,
            permissionGroups,
            assigned,
        ],
    );

    const knowsEverything = Boolean(
        editablePermissionGroups && assignedPermissionNames,
    );
    const total = modules.reduce(
        (sum, group) => sum + group.permissions.length,
        0,
    );
    const allowed = modules.reduce(
        (sum, group) =>
            sum +
            group.permissions.filter((permission) => permission.allowed).length,
        0,
    );
    const areas = modules.filter((group) =>
        group.permissions.some((permission) => permission.allowed),
    ).length;

    const editsPermissions = knowsEverything && (can.customize || can.manage);

    return (
        <>
            <Head title={role.label} />

            <PageContainer>
                <PageHeader
                    title={role.label}
                    back={{
                        href: rolesIndex(),
                        label: t('access.roles.back'),
                    }}
                    meta={
                        <>
                            {role.is_protected && (
                                <StatusPill
                                    tone="info"
                                    label={t('access.roles.protected')}
                                />
                            )}
                            {role.type === 'custom' && !role.is_archived && (
                                <StatusPill
                                    tone="neutral"
                                    label={t('access.roles.custom')}
                                />
                            )}
                            {role.is_customized && (
                                <StatusPill
                                    tone="warning"
                                    label={t('access.roles.customized_pill')}
                                />
                            )}
                            {role.is_archived && (
                                <StatusPill
                                    tone="neutral"
                                    label={t('access.roles.archived')}
                                />
                            )}
                        </>
                    }
                    description={role.description ?? undefined}
                    actions={
                        <>
                            {can.clone && (
                                <Button
                                    variant="outline"
                                    onClick={() => setCloning(true)}
                                >
                                    {t('access.roles.clone')}
                                </Button>
                            )}
                            {can.manage && (
                                <Button
                                    variant="outline"
                                    onClick={() => setEditingDetails(true)}
                                >
                                    {t('access.roles.edit_details')}
                                </Button>
                            )}
                            {editsPermissions && (
                                <Button
                                    onClick={() => setEditingPermissions(true)}
                                >
                                    <Pencil />
                                    {t('access.roles.edit_permissions_button')}
                                </Button>
                            )}
                        </>
                    }
                />

                {role.type === 'custom' && role.is_archived && (
                    <SectionCard>
                        <p className="text-sm">
                            {t('access.roles.archived_notice')}
                        </p>
                    </SectionCard>
                )}

                <StatCardGrid>
                    <StatCard
                        label={t('access.roles.figures.allowed')}
                        value={
                            role.is_protected
                                ? t('access.roles.figures.everything')
                                : knowsEverything
                                  ? t('access.roles.figures.of', {
                                        count: allowed,
                                        total,
                                    })
                                  : allowed
                        }
                        icon={KeyRound}
                        tone="brand"
                    />
                    <StatCard
                        label={t('access.roles.figures.areas')}
                        value={
                            role.is_protected
                                ? t('access.roles.figures.everything')
                                : knowsEverything
                                  ? t('access.roles.figures.of', {
                                        count: areas,
                                        total: modules.length,
                                    })
                                  : areas
                        }
                        icon={LayoutGrid}
                        tone="info"
                    />
                    <StatCard
                        label={t('access.roles.figures.people')}
                        value={role.holder_count}
                        icon={Users}
                        tone="success"
                    />
                    <StatCard
                        label={t('access.roles.figures.two_factor')}
                        value={
                            role.requires_two_factor
                                ? t('access.roles.figures.required')
                                : t('access.roles.figures.not_required')
                        }
                        icon={ShieldCheck}
                        tone={role.requires_two_factor ? 'warning' : 'neutral'}
                    />
                </StatCardGrid>

                <PermissionsSection
                    modules={modules}
                    grantsEverything={role.is_protected}
                    showsAll={knowsEverything}
                    isCustomized={role.is_customized}
                    canReset={can.customize && role.is_customized}
                    onReset={() => setResetting(true)}
                />

                <SectionCard title={t('access.roles.holders_heading')}>
                    {holders.length === 0 ? (
                        <EmptyState
                            description={t('access.roles.no_holders')}
                        />
                    ) : (
                        <PagedList items={holders} pageKey="holders_page" bleed>
                            {(rows) => (
                                <ul className="divide-border divide-y">
                                    {rows.map((holder) => (
                                        <li
                                            key={holder.public_id}
                                            className="flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                        >
                                            <div className="min-w-0">
                                                <div className="truncate text-sm font-medium">
                                                    {holder.name}
                                                </div>
                                                <div className="text-muted-foreground truncate text-sm">
                                                    {holder.email}
                                                </div>
                                            </div>
                                            <StatusPill
                                                tone={
                                                    holder.identity_status_tone
                                                }
                                                label={
                                                    holder.identity_status_label
                                                }
                                            />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </PagedList>
                    )}
                </SectionCard>

                {role.type === 'custom' && can.manage && (
                    <SectionCard
                        title={t('access.roles.archive')}
                        tone="destructive"
                        actions={
                            <Button
                                variant="destructive"
                                onClick={() => setArchiving(true)}
                            >
                                {t('access.roles.archive')}
                            </Button>
                        }
                    >
                        <p className="text-sm">
                            {t('access.roles.archive_description')}
                        </p>
                    </SectionCard>
                )}
            </PageContainer>

            {editsPermissions && editingPermissions && (
                <PermissionsPanel
                    role={role}
                    groups={editablePermissionGroups ?? []}
                    assigned={assignedPermissionNames ?? []}
                    customizing={can.customize}
                    onClose={() => setEditingPermissions(false)}
                />
            )}

            {can.manage && (
                <Dialog
                    open={editingDetails}
                    onOpenChange={(next) => !next && setEditingDetails(false)}
                >
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('access.roles.edit_details')}
                            </DialogTitle>
                        </DialogHeader>

                        <Form
                            {...RolesController.update.form(role.key)}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setEditingDetails(false)}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    {(assignedPermissionNames ?? []).map(
                                        (name) => (
                                            <input
                                                key={name}
                                                type="hidden"
                                                name="permissions[]"
                                                value={name}
                                            />
                                        ),
                                    )}
                                    <div className="grid gap-2">
                                        <Label htmlFor="role-edit-name">
                                            {t('access.roles.name')}
                                        </Label>
                                        <Input
                                            id="role-edit-name"
                                            name="name"
                                            defaultValue={role.key}
                                            required
                                            autoComplete="off"
                                            placeholder="order_manager"
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="role-edit-description">
                                            {t('access.roles.description')}
                                        </Label>
                                        <textarea
                                            id="role-edit-description"
                                            name="description"
                                            rows={2}
                                            defaultValue={
                                                role.description ?? ''
                                            }
                                            className={controlClass}
                                            placeholder={t(
                                                'placeholder.purpose',
                                            )}
                                        />
                                        <InputError
                                            message={errors.description}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="role-edit-reason">
                                            {t('access.roles.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="role_change"
                                            id="role-edit-reason"
                                            name="reason"
                                            rows={2}
                                            required
                                            minLength={5}
                                            className={controlClass}
                                        />
                                        <InputError message={errors.reason} />
                                    </div>

                                    <DialogFooter className="gap-2 sm:gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() =>
                                                setEditingDetails(false)
                                            }
                                            disabled={processing}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('access.roles.submit')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}

            {can.clone && (
                <Dialog
                    open={cloning}
                    onOpenChange={(next) => !next && setCloning(false)}
                >
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('access.roles.clone_title')}
                            </DialogTitle>
                            <DialogDescription className="sr-only">
                                {t('access.roles.clone_description')}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...RolesController.clone.form(role.key)}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setCloning(false)}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="clone-name">
                                            {t('access.roles.name')}
                                        </Label>
                                        <Input
                                            id="clone-name"
                                            name="name"
                                            required
                                            autoComplete="off"
                                            placeholder="order_manager"
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="clone-description">
                                            {t('access.roles.description')}
                                        </Label>
                                        <textarea
                                            id="clone-description"
                                            name="description"
                                            rows={2}
                                            className={controlClass}
                                            placeholder={t(
                                                'placeholder.purpose',
                                            )}
                                        />
                                        <InputError
                                            message={errors.description}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="clone-reason">
                                            {t('access.roles.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="role_change"
                                            id="clone-reason"
                                            name="reason"
                                            rows={2}
                                            required
                                            minLength={5}
                                            className={controlClass}
                                        />
                                        <InputError message={errors.reason} />
                                    </div>

                                    <DialogFooter className="gap-2 sm:gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() => setCloning(false)}
                                            disabled={processing}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('access.roles.clone')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}

            {can.customize && role.is_customized && (
                <ReasonDialog
                    context="role_change"
                    open={resetting}
                    onClose={() => setResetting(false)}
                    title={t('access.roles.reset_title')}
                    description={t('access.roles.reset_description')}
                    form={RolesController.resetPermissions.form(role.key)}
                    confirmLabel={t('access.roles.reset')}
                    destructive
                />
            )}

            <ReasonDialog
                context="role_change"
                open={archiving}
                onClose={() => setArchiving(false)}
                title={t('access.roles.archive_title')}
                description={t('access.roles.archive_description')}
                form={RolesController.archive.form(role.key)}
                confirmLabel={t('access.roles.archive')}
                destructive
            />
        </>
    );
}

/**
 * What the role may do, as text: each area in a card, every permission in it
 * with a tick or a dash. "Allowed" shows only what the role has.
 */
function PermissionsSection({
    modules,
    grantsEverything,
    showsAll,
    isCustomized,
    canReset,
    onReset,
}: {
    modules: ModuleView[];
    grantsEverything: boolean;
    showsAll: boolean;
    isCustomized: boolean;
    canReset: boolean;
    onReset: () => void;
}) {
    const { t } = useTranslation();
    const [search, setSearch] = useState('');
    const [show, setShow] = useState<'allowed' | 'all'>('allowed');

    const shown = modules
        .map((group) => ({
            ...group,
            permissions: group.permissions.filter(
                (permission) =>
                    (show === 'all' || permission.allowed) &&
                    (matchesSearch(search, group.module, permission.label) ||
                        matchesSearch(search, group.module)),
            ),
        }))
        .filter((group) => group.permissions.length > 0);

    if (grantsEverything) {
        return (
            <SectionCard title={t('access.roles.permissions_heading')}>
                <p className="text-sm">{t('access.roles.grants_everything')}</p>
            </SectionCard>
        );
    }

    return (
        <SectionCard
            title={t('access.roles.permissions_heading')}
            actions={
                canReset ? (
                    <Button variant="outline" size="sm" onClick={onReset}>
                        {t('access.roles.reset')}
                    </Button>
                ) : undefined
            }
        >
            {isCustomized && (
                <p className="mb-4 text-sm">
                    {t('access.roles.customize_notice')}
                </p>
            )}

            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                <div className="relative sm:max-w-sm sm:flex-1">
                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                    <Input
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('common.search.permissions')}
                        title={t('access.roles.find_permission')}
                        aria-label={t('access.roles.find_permission')}
                        className="pl-9"
                    />
                </div>
                {showsAll && (
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        value={show}
                        onValueChange={(value) =>
                            value && setShow(value as 'allowed' | 'all')
                        }
                    >
                        <ToggleGroupItem value="allowed">
                            {t('access.roles.show_allowed')}
                        </ToggleGroupItem>
                        <ToggleGroupItem value="all">
                            {t('access.roles.show_all')}
                        </ToggleGroupItem>
                    </ToggleGroup>
                )}
            </div>

            {shown.length === 0 ? (
                <EmptyState
                    description={
                        search.trim() !== ''
                            ? t('access.roles.no_permission_matches')
                            : t('access.roles.nothing_allowed')
                    }
                />
            ) : (
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {shown.map((group) => {
                        const all = modules.find(
                            (candidate) => candidate.module === group.module,
                        );
                        const count =
                            all?.permissions.filter(
                                (permission) => permission.allowed,
                            ).length ?? 0;

                        return (
                            <div
                                key={group.module}
                                className="border-border rounded-xl border p-4"
                            >
                                <div className="mb-2 flex items-center justify-between gap-2">
                                    <h3 className="text-sm font-semibold">
                                        {group.module}
                                    </h3>
                                    {showsAll && (
                                        <span className="text-muted-foreground text-sm tabular-nums">
                                            {t('access.roles.figures.of', {
                                                count,
                                                total:
                                                    all?.permissions.length ??
                                                    0,
                                            })}
                                        </span>
                                    )}
                                </div>
                                <ul className="grid gap-1.5">
                                    {group.permissions.map((permission) => (
                                        <li
                                            key={permission.key}
                                            className={cn(
                                                'flex items-center gap-2 text-sm',
                                                !permission.allowed &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            {permission.allowed ? (
                                                <Check
                                                    className="text-brand size-4 shrink-0"
                                                    aria-label={t(
                                                        'access.roles.allowed',
                                                    )}
                                                />
                                            ) : (
                                                <Minus
                                                    className="size-4 shrink-0"
                                                    aria-label={t(
                                                        'access.roles.not_allowed',
                                                    )}
                                                />
                                            )}
                                            {permission.label}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        );
                    })}
                </div>
            )}
        </SectionCard>
    );
}

/**
 * The panel permissions are changed in: a search, "Select all" and "Clear
 * all", each area with its own tick for all of it, and a reason. Nothing
 * changes until Save.
 */
function PermissionsPanel({
    role,
    groups,
    assigned,
    customizing,
    onClose,
}: {
    role: RoleSummary;
    groups: EditablePermissionGroup[];
    assigned: string[];
    customizing: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<Set<string>>(
        () => new Set(assigned),
    );
    const [search, setSearch] = useState('');

    const toggle = (names: string[], on: boolean) =>
        setSelected((current) => {
            const next = new Set(current);
            names.forEach((name) => (on ? next.add(name) : next.delete(name)));

            return next;
        });

    const allNames = groups.flatMap((group) =>
        group.permissions.map((permission) => permission.name),
    );

    const shown = groups
        .map((group) => ({
            ...group,
            permissions: group.permissions.filter(
                (permission) =>
                    matchesSearch(search, group.module, permission.label) ||
                    matchesSearch(search, group.module),
            ),
        }))
        .filter((group) => group.permissions.length > 0);

    const form = customizing
        ? RolesController.updatePermissions.form(role.key)
        : RolesController.update.form(role.key);

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="w-full sm:max-w-2xl">
                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    {({ errors, processing }) => (
                        <>
                            <SheetHeader>
                                <SheetTitle>
                                    {t('access.roles.edit_permissions_button')}
                                </SheetTitle>
                                <SheetDescription>
                                    {customizing
                                        ? t(
                                              'access.roles.customize_description',
                                          )
                                        : t('access.roles.panel_description')}
                                </SheetDescription>
                            </SheetHeader>

                            {!customizing && (
                                <>
                                    <input
                                        type="hidden"
                                        name="name"
                                        value={role.key}
                                    />
                                    <input
                                        type="hidden"
                                        name="description"
                                        value={role.description ?? ''}
                                    />
                                </>
                            )}
                            {[...selected].map((name) => (
                                <input
                                    key={name}
                                    type="hidden"
                                    name="permissions[]"
                                    value={name}
                                />
                            ))}

                            <div className="grid gap-3 px-4 pb-3">
                                <div className="relative">
                                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                    <Input
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        placeholder={t(
                                            'common.search.permissions',
                                        )}
                                        title={t(
                                            'access.roles.find_permission',
                                        )}
                                        aria-label={t(
                                            'access.roles.find_permission',
                                        )}
                                        className="pl-9"
                                    />
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => toggle(allNames, true)}
                                    >
                                        {t('access.roles.select_all')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => toggle(allNames, false)}
                                    >
                                        {t('access.roles.clear_all')}
                                    </Button>
                                    <span className="ml-auto text-sm font-medium tabular-nums">
                                        {t('access.roles.figures.of', {
                                            count: selected.size,
                                            total: allNames.length,
                                        })}
                                    </span>
                                </div>
                            </div>

                            <div className="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 pb-4">
                                {shown.length === 0 && (
                                    <EmptyState
                                        description={t(
                                            'access.roles.no_permission_matches',
                                        )}
                                    />
                                )}
                                {shown.map((group) => {
                                    const names = groups
                                        .find(
                                            (candidate) =>
                                                candidate.module ===
                                                group.module,
                                        )!
                                        .permissions.map(
                                            (permission) => permission.name,
                                        );
                                    const on = names.filter((name) =>
                                        selected.has(name),
                                    ).length;
                                    const moduleId = `module-${group.module.replace(/\W+/g, '-')}`;

                                    return (
                                        <fieldset
                                            key={group.module}
                                            className="border-border rounded-xl border"
                                        >
                                            <legend className="sr-only">
                                                {group.module}
                                            </legend>
                                            <div className="bg-muted/40 flex items-center gap-3 rounded-t-xl border-b px-3 py-2.5">
                                                <Checkbox
                                                    id={moduleId}
                                                    checked={
                                                        on === names.length
                                                            ? true
                                                            : on === 0
                                                              ? false
                                                              : 'indeterminate'
                                                    }
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        toggle(
                                                            names,
                                                            checked === true,
                                                        )
                                                    }
                                                />
                                                <Label
                                                    htmlFor={moduleId}
                                                    className="flex-1 font-semibold"
                                                >
                                                    {group.module}
                                                </Label>
                                                <span className="text-muted-foreground text-sm tabular-nums">
                                                    {t(
                                                        'access.roles.figures.of',
                                                        {
                                                            count: on,
                                                            total: names.length,
                                                        },
                                                    )}
                                                </span>
                                            </div>
                                            <div className="grid gap-1 p-2 sm:grid-cols-2">
                                                {group.permissions.map(
                                                    (permission) => {
                                                        const id = `permission-${permission.name}`;

                                                        return (
                                                            <div
                                                                key={
                                                                    permission.name
                                                                }
                                                                className="hover:bg-surface-hover flex min-h-9 items-center gap-2.5 rounded-md px-2"
                                                            >
                                                                <Checkbox
                                                                    id={id}
                                                                    checked={selected.has(
                                                                        permission.name,
                                                                    )}
                                                                    onCheckedChange={(
                                                                        checked,
                                                                    ) =>
                                                                        toggle(
                                                                            [
                                                                                permission.name,
                                                                            ],
                                                                            checked ===
                                                                                true,
                                                                        )
                                                                    }
                                                                />
                                                                <Label
                                                                    htmlFor={id}
                                                                    className="flex-1 cursor-pointer font-normal"
                                                                >
                                                                    {
                                                                        permission.label
                                                                    }
                                                                </Label>
                                                            </div>
                                                        );
                                                    },
                                                )}
                                            </div>
                                        </fieldset>
                                    );
                                })}
                                <InputError message={errors.permissions} />
                            </div>

                            <SheetFooter className="border-border border-t">
                                <div className="grid w-full gap-2">
                                    <Label htmlFor="role-permissions-reason">
                                        {t('access.roles.reason')}
                                    </Label>
                                    <ReasonTextarea
                                        context="role_change"
                                        id="role-permissions-reason"
                                        name="reason"
                                        rows={2}
                                        required
                                        minLength={5}
                                        className={controlClass}
                                    />
                                    <InputError message={errors.reason} />
                                    <div className="flex justify-end gap-2 pt-1">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={onClose}
                                            disabled={processing}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('access.roles.customize_submit')}
                                        </Button>
                                    </div>
                                </div>
                            </SheetFooter>
                        </>
                    )}
                </Form>
            </SheetContent>
        </Sheet>
    );
}

RoleShow.layout = {
    breadcrumbs: [{ title: 'access.roles.title', href: rolesIndex() }],
};
