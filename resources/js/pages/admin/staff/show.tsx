import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { KeyRound, Pencil, Trash2 } from '@/components/icons';
import type { DiallingCode } from '@/components/forms/phone-field';
import PhoneFormInput from '@/components/forms/phone-form-input';
import ReasonDialog from '@/components/forms/reason-dialog';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PasswordInput from '@/components/password-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import PlatformStaffController from '@/actions/App/Http/Controllers/Admin/PlatformStaffController';
import StaffChangeRequestController from '@/actions/App/Http/Controllers/Admin/StaffChangeRequestController';
import { index as staffIndex } from '@/routes/admin/staff';
import type { StatusTone } from '@/lib/status';
import ReasonTextarea from '@/components/forms/reason-textarea';

type StaffMember = {
    public_id: string;
    name: string;
    email: string;
    mobile: string | null;
    role_label: string | null;
    requires_two_factor: boolean;
    two_factor_enabled: boolean;
    identity_status: 'active' | 'locked' | 'suspended' | 'closed';
    identity_status_label: string;
    identity_status_tone: StatusTone;
    last_login_at: string | null;
};

type PermissionGroup = {
    module: string;
    actions: string[];
};

type RoleOption = {
    key: string;
    label: string;
};

type ChangeRequest = {
    id: string;
    change: 'suspend' | 'deactivate' | 'change_roles';
    change_label: string;
    roles: string[] | null;
    reason: string;
    requested_by: string;
    requested_at: string;
    expires_at: string;
    can_decide: boolean;
    can_withdraw: boolean;
};

type Props = {
    staffMember: StaffMember;
    permissionGroups: PermissionGroup[];
    roles: RoleOption[];
    assignedRoles: string[];
    can: {
        manageRoles: boolean;
        manageStatus: boolean;
        resendInvite: boolean;
        editDetails: boolean;
        changePassword: boolean;
        remove: boolean;
    };
    dialling_codes?: DiallingCode[];
    needsApproval: boolean;
    protection: string | null;
    requests: ChangeRequest[];
};

type StatusAction = 'activate' | 'suspend' | 'deactivate';

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One platform staff member: their effective permissions, role assignment,
 * and sign-in status (Platform Staff management).
 *
 * Every safety guard lives in AssignPlatformRole, ChangeIdentityAccess and
 * UserPolicy -- this page only renders what `can` and `roles` already
 * decided server-side; a role missing from the `roles` list (Super Admin,
 * unless the viewer already holds it) is not offered here because granting
 * it would itself be the escalation the backend refuses.
 *
 * When the viewer is a Super Admin looking at another Super Admin
 * (`needsApproval`), suspending, closing and re-roling file a request that
 * person must approve; their open requests are listed here, where the person
 * they are about approves or rejects them and the requester may withdraw.
 */
export default function PlatformStaffShow({
    staffMember,
    permissionGroups,
    roles,
    assignedRoles,
    can,
    needsApproval,
    protection,
    requests,
    dialling_codes = [],
}: Props) {
    const { t } = useTranslation();
    const [statusAction, setStatusAction] = useState<StatusAction | null>(null);
    const [editing, setEditing] = useState<'details' | 'password' | null>(null);
    const [deleting, setDeleting] = useState(false);

    const statusActionRoute = {
        activate: PlatformStaffController.activate,
        suspend: PlatformStaffController.suspend,
        deactivate: PlatformStaffController.deactivate,
    }[statusAction ?? 'activate'];

    return (
        <>
            <Head title={staffMember.name} />

            <PageContainer width="narrow">
                <PageHeader
                    title={staffMember.name}
                    description={staffMember.email}
                    back={{
                        href: staffIndex(),
                        label: t('access.staff.back'),
                    }}
                    meta={
                        <StatusPill
                            tone={staffMember.identity_status_tone}
                            label={staffMember.identity_status_label}
                        />
                    }
                    actions={
                        can.resendInvite && (
                            <Form
                                {...PlatformStaffController.resendInvite.form(
                                    staffMember.public_id,
                                )}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('access.staff.resend_invite')}
                                    </Button>
                                )}
                            </Form>
                        )
                    }
                />

                {requests.length > 0 && <ChangeRequests requests={requests} />}

                {protection !== null && requests.length === 0 && (
                    <Notice tone="neutral">{protection}</Notice>
                )}

                {needsApproval && (can.manageRoles || can.manageStatus) && (
                    <Notice tone="info">
                        {t('access.staff.approval_explainer')}
                    </Notice>
                )}

                <SectionCard
                    title={t('access.staff.login_details')}
                    actions={
                        (can.editDetails || can.changePassword) && (
                            <div className="flex flex-wrap gap-2">
                                {can.changePassword && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setEditing('password')}
                                    >
                                        <KeyRound />
                                        {t('access.staff.change_password')}
                                    </Button>
                                )}
                                {can.editDetails && (
                                    <Button
                                        size="sm"
                                        onClick={() => setEditing('details')}
                                    >
                                        <Pencil />
                                        {t('access.staff.edit_details')}
                                    </Button>
                                )}
                            </div>
                        )
                    }
                >
                    <dl className="grid gap-4 sm:grid-cols-2">
                        <Detail label={t('access.staff.name')}>
                            {staffMember.name}
                        </Detail>
                        <Detail label={t('access.staff.email')}>
                            {staffMember.email}
                        </Detail>
                        <Detail label={t('access.staff.mobile_label')}>
                            {staffMember.mobile ?? t('access.staff.no_mobile')}
                        </Detail>
                        <Detail label={t('access.staff.password')}>
                            {t('access.staff.password_hidden')}
                        </Detail>
                    </dl>
                </SectionCard>

                {can.manageStatus && (
                    <SectionCard title={t('access.staff.sign_in_status')}>
                        {statusAction === null ? (
                            <div className="flex flex-wrap gap-2 max-sm:*:flex-1">
                                {staffMember.identity_status !== 'active' && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            setStatusAction('activate')
                                        }
                                    >
                                        {t('access.staff.activate')}
                                    </Button>
                                )}
                                {staffMember.identity_status !== 'suspended' &&
                                    staffMember.identity_status !==
                                        'closed' && (
                                        <Button
                                            variant="outline"
                                            onClick={() =>
                                                setStatusAction('suspend')
                                            }
                                        >
                                            {t('access.staff.suspend')}
                                        </Button>
                                    )}
                                {staffMember.identity_status !== 'closed' && (
                                    <Button
                                        variant="destructive"
                                        onClick={() =>
                                            setStatusAction('deactivate')
                                        }
                                    >
                                        {t('access.staff.deactivate')}
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <Form
                                {...statusActionRoute.form(
                                    staffMember.public_id,
                                )}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setStatusAction(null)}
                                className="grid gap-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <p className="text-sm font-medium">
                                            {t(
                                                `access.staff.confirm_${statusAction}`,
                                            )}
                                        </p>
                                        {statusAction === 'deactivate' && (
                                            <p className="text-danger text-xs">
                                                {t(
                                                    'access.staff.deactivate_is_permanent',
                                                )}
                                            </p>
                                        )}
                                        <div className="grid gap-2">
                                            <Label htmlFor="status-reason">
                                                {t('access.staff.reason')}
                                            </Label>
                                            <ReasonTextarea
                                                context={
                                                    statusAction === 'activate'
                                                        ? 'staff_activate'
                                                        : 'staff_suspend'
                                                }
                                                id="status-reason"
                                                name="reason"
                                                rows={2}
                                                required
                                                minLength={5}
                                                className={controlClass}
                                            />
                                            <InputError
                                                message={errors.reason}
                                            />
                                        </div>
                                        <div className="flex gap-2 max-sm:*:flex-1">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                onClick={() =>
                                                    setStatusAction(null)
                                                }
                                            >
                                                {t('common.actions.cancel')}
                                            </Button>
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                {processing && <Spinner />}
                                                {needsApproval &&
                                                statusAction !== 'activate'
                                                    ? t(
                                                          'access.staff.request_approval',
                                                      )
                                                    : t(
                                                          `access.staff.${statusAction}`,
                                                      )}
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        )}
                    </SectionCard>
                )}

                {can.manageRoles && (
                    <SectionCard title={t('access.staff.manage_roles')}>
                        <Form
                            {...PlatformStaffController.updateRoles.form(
                                staffMember.public_id,
                            )}
                            options={{ preserveScroll: true }}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <fieldset className="grid gap-2 max-sm:gap-0">
                                        <legend className="text-xs font-medium">
                                            {t('access.staff.roles')}
                                        </legend>
                                        {roles.map((role) => (
                                            <label
                                                key={role.key}
                                                className="flex items-center gap-2 text-sm max-sm:min-h-9"
                                            >
                                                <input
                                                    type="checkbox"
                                                    name="roles[]"
                                                    value={role.key}
                                                    defaultChecked={assignedRoles.includes(
                                                        role.key,
                                                    )}
                                                    className="accent-brand"
                                                />
                                                {role.label}
                                            </label>
                                        ))}
                                        <InputError message={errors.roles} />
                                    </fieldset>

                                    <div className="grid gap-2">
                                        <Label htmlFor="roles-reason">
                                            {t('access.staff.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="staff_roles"
                                            id="roles-reason"
                                            name="reason"
                                            rows={2}
                                            required
                                            minLength={5}
                                            className={controlClass}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t('access.staff.reason_help')}
                                        </p>
                                        <InputError message={errors.reason} />
                                    </div>

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="w-full sm:w-fit"
                                    >
                                        {processing && <Spinner />}
                                        {needsApproval
                                            ? t('access.staff.request_approval')
                                            : t('access.staff.submit')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </SectionCard>
                )}

                <SectionCard title={t('access.staff.effective_permissions')}>
                    <ul className="divide-border divide-y">
                        {permissionGroups.map((group) => (
                            <li
                                key={group.module}
                                className="py-3 first:pt-0 last:pb-0"
                            >
                                <div className="text-sm font-medium">
                                    {group.module}
                                </div>
                                <div className="text-muted-foreground text-xs">
                                    {group.actions.join(', ')}
                                </div>
                            </li>
                        ))}
                    </ul>
                </SectionCard>

                {can.remove && (
                    <SectionCard
                        title={t('access.staff.delete_card')}
                        tone="destructive"
                        actions={
                            <Button
                                variant="destructive"
                                onClick={() => setDeleting(true)}
                            >
                                <Trash2 />
                                {t('access.staff.delete')}
                            </Button>
                        }
                    >
                        <p className="text-sm">
                            {t('access.staff.delete_card_description')}
                        </p>
                    </SectionCard>
                )}
            </PageContainer>

            {can.editDetails && (
                <Dialog
                    open={editing === 'details'}
                    onOpenChange={(next) => !next && setEditing(null)}
                >
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('access.staff.edit_details_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('access.staff.edit_details_description')}
                            </DialogDescription>
                        </DialogHeader>
                        <Form
                            {...PlatformStaffController.updateDetails.form(
                                staffMember.public_id,
                            )}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setEditing(null)}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-edit-name">
                                            {t('access.staff.name')}
                                        </Label>
                                        <Input
                                            id="staff-edit-name"
                                            name="name"
                                            defaultValue={staffMember.name}
                                            required
                                            autoComplete="off"
                                            placeholder={t(
                                                'placeholder.person',
                                            )}
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-edit-email">
                                            {t('access.staff.email')}
                                        </Label>
                                        <Input
                                            id="staff-edit-email"
                                            name="email"
                                            type="email"
                                            defaultValue={staffMember.email}
                                            required
                                            autoComplete="off"
                                            placeholder="email@example.com"
                                        />
                                        <InputError message={errors.email} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-edit-mobile">
                                            {t('access.staff.mobile')}
                                        </Label>
                                        <PhoneFormInput
                                            id="staff-edit-mobile"
                                            name="mobile"
                                            codes={dialling_codes}
                                            defaultValue={staffMember.mobile}
                                            autoComplete="off"
                                            hideMessage={
                                                errors.mobile !== undefined
                                            }
                                        />
                                        <InputError message={errors.mobile} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-edit-reason">
                                            {t('access.staff.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="account_details"
                                            id="staff-edit-reason"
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
                                            onClick={() => setEditing(null)}
                                            disabled={processing}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('access.staff.submit')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}

            {can.changePassword && (
                <Dialog
                    open={editing === 'password'}
                    onOpenChange={(next) => !next && setEditing(null)}
                >
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('access.staff.change_password_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('access.staff.change_password_description')}
                            </DialogDescription>
                        </DialogHeader>
                        <Form
                            {...PlatformStaffController.updatePassword.form(
                                staffMember.public_id,
                            )}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setEditing(null)}
                            resetOnError={['password', 'password_confirmation']}
                            className="grid gap-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-new-password">
                                            {t('access.staff.new_password')}
                                        </Label>
                                        <PasswordInput
                                            id="staff-new-password"
                                            name="password"
                                            required
                                            autoComplete="new-password"
                                            placeholder={t(
                                                'placeholder.password_new',
                                            )}
                                        />
                                        <InputError message={errors.password} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-new-password-confirmation">
                                            {t(
                                                'access.staff.password_confirmation',
                                            )}
                                        </Label>
                                        <PasswordInput
                                            id="staff-new-password-confirmation"
                                            name="password_confirmation"
                                            required
                                            autoComplete="new-password"
                                            placeholder={t(
                                                'placeholder.password_again',
                                            )}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="staff-password-reason">
                                            {t('access.staff.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="account_details"
                                            id="staff-password-reason"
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
                                            onClick={() => setEditing(null)}
                                            disabled={processing}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('access.staff.change_password')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}

            {can.remove && (
                <ReasonDialog
                    context="staff_suspend"
                    open={deleting}
                    onClose={() => setDeleting(false)}
                    title={t('access.staff.delete_title', {
                        name: staffMember.name,
                    })}
                    description={t('access.staff.delete_description')}
                    form={PlatformStaffController.destroy.form(
                        staffMember.public_id,
                    )}
                    confirmLabel={t('access.staff.delete')}
                    destructive
                />
            )}
        </>
    );
}

function when(iso: string): string {
    return new Date(iso).toLocaleString();
}

/**
 * Changes another Super Admin asked to make to this login. The person they
 * are about approves (with a freshly confirmed password) or rejects; the one
 * who asked may withdraw. Everyone else only sees that they are waiting.
 */
function ChangeRequests({ requests }: { requests: ChangeRequest[] }) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('access.requests.title')}>
            <ul className="divide-border divide-y">
                {requests.map((request) => (
                    <li
                        key={request.id}
                        className="grid gap-3 py-4 first:pt-0 last:pb-0"
                    >
                        <div className="grid gap-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-sm font-medium">
                                    {request.change_label}
                                </span>
                                <StatusPill
                                    tone="warning"
                                    label={t('access.requests.status.pending')}
                                />
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {t('access.requests.requested_by', {
                                    name: request.requested_by,
                                })}
                                {' · '}
                                {when(request.requested_at)}
                                {' · '}
                                {t('access.requests.expires', {
                                    date: when(request.expires_at),
                                })}
                            </p>
                            {request.roles !== null && (
                                <p className="text-sm">
                                    {t('access.requests.roles')}:{' '}
                                    {request.roles.join(', ')}
                                </p>
                            )}
                            <p className="text-sm">
                                <span className="text-muted-foreground">
                                    {t('access.requests.reason')}:{' '}
                                </span>
                                {request.reason}
                            </p>
                        </div>

                        {request.can_decide && (
                            <div className="grid gap-3">
                                <p className="text-muted-foreground text-xs">
                                    {t('access.requests.approve_help')}
                                </p>
                                <Form
                                    {...StaffChangeRequestController.approve.form(
                                        request.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="grid gap-2"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <Label
                                                htmlFor={`approve-note-${request.id}`}
                                            >
                                                {t('access.requests.note')}
                                            </Label>
                                            <textarea
                                                id={`approve-note-${request.id}`}
                                                name="note"
                                                rows={2}
                                                className={controlClass}
                                                placeholder={t(
                                                    'placeholder.note',
                                                )}
                                            />
                                            <InputError
                                                message={errors.request}
                                            />
                                            <Button
                                                type="submit"
                                                variant="destructive"
                                                disabled={processing}
                                                className="w-full sm:w-fit"
                                            >
                                                {processing && <Spinner />}
                                                {t('access.requests.approve')}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                                <ReasonForm
                                    form={StaffChangeRequestController.reject.form(
                                        request.id,
                                    )}
                                    id={`reject-${request.id}`}
                                    label={t('access.requests.reject_reason')}
                                    submit={t('access.requests.reject')}
                                />
                            </div>
                        )}

                        {request.can_withdraw && (
                            <ReasonForm
                                form={StaffChangeRequestController.withdraw.form(
                                    request.id,
                                )}
                                id={`withdraw-${request.id}`}
                                label={t('access.requests.withdraw_reason')}
                                submit={t('access.requests.withdraw')}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

function ReasonForm({
    form,
    id,
    label,
    submit,
}: {
    form: ReturnType<typeof StaffChangeRequestController.reject.form>;
    id: string;
    label: string;
    submit: string;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...form}
            options={{ preserveScroll: true }}
            className="grid gap-2"
        >
            {({ errors, processing }) => (
                <>
                    <Label htmlFor={id}>{label}</Label>
                    <textarea
                        id={id}
                        name="reason"
                        rows={2}
                        required
                        minLength={5}
                        className={controlClass}
                        placeholder={t('reasons.write')}
                    />
                    <InputError message={errors.reason ?? errors.request} />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing}
                        className="w-full sm:w-fit"
                    >
                        {processing && <Spinner />}
                        {submit}
                    </Button>
                </>
            )}
        </Form>
    );
}

PlatformStaffShow.layout = {
    breadcrumbs: [{ title: 'access.staff.title', href: staffIndex() }],
};

function Detail({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="min-w-0">
            <dt className="text-muted-foreground text-sm">{label}</dt>
            <dd className="mt-0.5 truncate text-sm font-medium">{children}</dd>
        </div>
    );
}
