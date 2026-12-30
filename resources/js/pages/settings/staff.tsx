import { Users } from '@/components/icons';
import { useRestriction } from '@/lib/restrictions';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, router, usePage } from '@inertiajs/react';
import ConfirmButton from '@/components/confirm/confirm-button';
import EditCard, { EditForm, EditFormActions } from '@/components/edit-card';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import PermissionDeniedState from '@/components/states/permission-denied-state';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import StaffController from '@/actions/App/Http/Controllers/Erp/StaffController';
import type {
    StaffAllowance,
    StaffInvitation,
    StaffMember,
} from '@/types/account';

type Props = {
    staff: StaffMember[];
    invitations: StaffInvitation[];
    allowance: StaffAllowance;
    roles: { value: string; label: string }[];
    can: { invite: boolean };
};

export default function Staff({
    staff,
    invitations,
    allowance,
    roles,
    can,
}: Props) {
    const { t } = useTranslation();
    const getInitials = useInitials();
    const teamLocked = useRestriction('team_management') !== null;
    const { account } = usePage().props;

    // A package with no staff facility has no staff page. The route refuses
    // too; this is what the person sees if they arrive by a stale link.
    if (!account?.allowsStaff) {
        return (
            <>
                <Head title={t('common.settings.staff.title')} />
                <PermissionDeniedState
                    title={t('common.settings.staff.no_package_title')}
                    description={t(
                        'common.settings.staff.no_package_description',
                    )}
                />
            </>
        );
    }

    const seatsLeft =
        allowance.remaining === null
            ? t('common.settings.staff.unlimited')
            : t('common.settings.staff.seats_used', {
                  used: allowance.used,
                  limit: allowance.limit ?? 0,
              });

    const onlyYou = staff.length === 1 && invitations.length === 0;

    /*
     * Laid out like every Banij settings page (2026-12-27): the people in a
     * card, the invitations waiting in another, and Invite opening its form
     * inside its own card.
     */
    return (
        <>
            <Head title={t('common.settings.staff.title')} />

            <h1 className="sr-only">{t('common.settings.staff.title')}</h1>

            <RestrictionNotices features={['team_management']} />

            <SectionCard
                title={t('common.settings.staff.title')}
                badge={<StatusPill tone="neutral" label={seatsLeft} />}
                contentClassName="p-0"
            >
                <ul className="divide-y" data-test="staff-list">
                    {staff.map((member) => (
                        <li
                            key={member.id}
                            className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span
                                    aria-hidden="true"
                                    className="bg-brand-subtle text-brand flex size-9 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                                >
                                    {getInitials(member.name)}
                                </span>
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <p className="truncate text-sm font-medium">
                                            {member.name}
                                        </p>
                                        {member.isYou && (
                                            <StatusPill
                                                tone="success"
                                                className="capitalize"
                                                label={t(
                                                    'common.settings.staff.you',
                                                )}
                                            />
                                        )}
                                    </div>
                                    <p className="text-muted-foreground truncate text-sm">
                                        {member.email}
                                    </p>
                                </div>
                            </div>

                            {/*
                             * The owner has no controls at all — not
                             * disabled ones. They cannot be removed or given
                             * a different role through staff management (D1),
                             * and offering the buttons would suggest
                             * otherwise.
                             */}
                            {member.canManage ? (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Select
                                        defaultValue={member.role}
                                        onValueChange={(role) => {
                                            if (role === member.role) {
                                                return;
                                            }

                                            router.patch(
                                                StaffController.updateRole.url(
                                                    member.id,
                                                ),
                                                { role },
                                                { preserveScroll: true },
                                            );
                                        }}
                                    >
                                        <SelectTrigger
                                            className="w-36"
                                            aria-label={t(
                                                'common.settings.staff.permissions_for',
                                                { name: member.name },
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {roles.map((role) => (
                                                <SelectItem
                                                    key={role.value}
                                                    value={role.value}
                                                >
                                                    {role.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>

                                    <ConfirmButton
                                        variant="ghost"
                                        size="sm"
                                        className="text-danger hover:bg-danger-subtle hover:text-danger"
                                        onClick={() =>
                                            router.delete(
                                                StaffController.remove.url(
                                                    member.id,
                                                ),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t('common.settings.staff.remove')}
                                    </ConfirmButton>
                                </div>
                            ) : (
                                <StatusPill
                                    tone="neutral"
                                    label={member.roleLabel}
                                />
                            )}
                        </li>
                    ))}
                </ul>

                {onlyYou && (
                    <div className="border-t p-4 sm:p-5">
                        <Notice
                            inset
                            tone="neutral"
                            icon={Users}
                            title={t('common.settings.staff.only_person_title')}
                        >
                            {t('common.settings.staff.only_person_description')}
                        </Notice>
                    </div>
                )}
            </SectionCard>

            {invitations.length > 0 && (
                <SectionCard
                    title={t('common.settings.staff.invitations')}
                    badge={
                        <StatusPill
                            tone="info"
                            label={String(invitations.length)}
                        />
                    }
                    contentClassName="p-0"
                >
                    <ul className="divide-y">
                        {invitations.map((invitation) => (
                            <li
                                key={invitation.id}
                                className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5"
                            >
                                <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                    <p className="truncate text-sm font-medium">
                                        {invitation.email}
                                    </p>
                                    <StatusPill
                                        tone="neutral"
                                        label={invitation.roleLabel}
                                    />
                                </div>

                                <ConfirmButton
                                    variant="ghost"
                                    size="sm"
                                    className="text-danger hover:bg-danger-subtle hover:text-danger"
                                    onClick={() =>
                                        router.delete(
                                            StaffController.revokeInvitation.url(
                                                invitation.id,
                                            ),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('common.settings.staff.withdraw')}
                                </ConfirmButton>
                            </li>
                        ))}
                    </ul>
                </SectionCard>
            )}

            {can.invite && !teamLocked && (
                <EditCard
                    adding
                    title={t('common.settings.staff.invite_title')}
                    description={t('common.settings.staff.invite_description')}
                    editLabel={t('common.settings.staff.invite')}
                >
                    <EditForm
                        {...StaffController.invite.form()}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="email">
                                        {t(
                                            'common.settings.staff.email_address',
                                        )}
                                    </Label>
                                    <Input
                                        id="email"
                                        name="email"
                                        type="email"
                                        required
                                        autoComplete="off"
                                        placeholder="email@example.com"
                                    />
                                    <InputError message={errors.email} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="role">
                                        {t('common.settings.staff.permissions')}
                                    </Label>
                                    <NativeSelect
                                        id="role"
                                        name="role"
                                        defaultValue="staff"
                                    >
                                        {roles.map((role) => (
                                            <option
                                                key={role.value}
                                                value={role.value}
                                            >
                                                {role.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError message={errors.role} />
                                </div>

                                <EditFormActions
                                    processing={processing}
                                    saveLabel={t(
                                        'common.settings.staff.send_invitation',
                                    )}
                                />
                            </>
                        )}
                    </EditForm>
                </EditCard>
            )}
        </>
    );
}
