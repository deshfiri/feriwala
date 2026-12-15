import PhoneFormInput from '@/components/forms/phone-form-input';
import type { DiallingCode } from '@/components/forms/phone-field';
import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import PlatformStaffController from '@/actions/App/Http/Controllers/Admin/PlatformStaffController';
import { index as staffIndex } from '@/routes/admin/staff';
import ReasonTextarea from '@/components/forms/reason-textarea';

type RoleOption = {
    key: string;
    label: string;
};

type Props = {
    roles: RoleOption[];
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

type SignInMethod = 'invite' | 'password';

/**
 * Add a brand-new platform staff member (Platform Staff management).
 *
 * By default the person is emailed a link to set their own password, through
 * the same password-reset mechanism a "forgot password" flow already uses.
 * When email cannot be relied on, the admin may set the password instead and
 * hand it over privately; no email is sent then.
 */
export default function PlatformStaffCreate({
    roles,
    dialling_codes = [],
    sign_in_address,
}: Props & { dialling_codes?: DiallingCode[]; sign_in_address: string }) {
    const { t } = useTranslation();
    const [signIn, setSignIn] = useState<SignInMethod>('invite');
    const submitLabel =
        signIn === 'password'
            ? t('access.staff.create')
            : t('access.staff.invite');

    return (
        <>
            <Head title={t('access.staff.invite')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('access.staff.invite')}
                    description={t('access.staff.invite_description')}
                    back={{
                        href: staffIndex(),
                        label: t('access.staff.back'),
                    }}
                />

                <SectionCard>
                    <Form
                        {...PlatformStaffController.store.form()}
                        options={{ preserveScroll: true }}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="staff-name">
                                        {t('access.staff.name')}
                                    </Label>
                                    <Input
                                        id="staff-name"
                                        name="name"
                                        required
                                        autoComplete="off"
                                    />
                                    <InputError message={errors.name} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="staff-email">
                                        {t('access.staff.email')}
                                    </Label>
                                    <Input
                                        id="staff-email"
                                        name="email"
                                        type="email"
                                        required
                                        autoComplete="off"
                                    />
                                    <InputError message={errors.email} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="staff-mobile">
                                        {t('access.staff.mobile')}
                                    </Label>
                                    <PhoneFormInput
                                        id="staff-mobile"
                                        name="mobile"
                                        codes={dialling_codes}
                                        autoComplete="off"
                                        hideMessage={
                                            errors.mobile !== undefined
                                        }
                                    />
                                    <InputError message={errors.mobile} />
                                </div>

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
                                                className="accent-brand"
                                            />
                                            {role.label}
                                        </label>
                                    ))}
                                    <InputError message={errors.roles} />
                                </fieldset>

                                <fieldset className="grid gap-2">
                                    <legend className="text-xs font-medium">
                                        {t('access.staff.sign_in_method')}
                                    </legend>
                                    {(
                                        [
                                            ['invite', 'sign_in_invite'],
                                            ['password', 'sign_in_password'],
                                        ] as const
                                    ).map(([method, line]) => (
                                        <label
                                            key={method}
                                            className="flex items-start gap-2 text-sm"
                                        >
                                            <input
                                                type="radio"
                                                name="sign_in"
                                                value={method}
                                                checked={signIn === method}
                                                onChange={() =>
                                                    setSignIn(method)
                                                }
                                                className="accent-brand mt-1"
                                            />
                                            <span className="grid gap-0.5">
                                                <span>
                                                    {t(`access.staff.${line}`)}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    {t(
                                                        `access.staff.${line}_help`,
                                                        {
                                                            address:
                                                                sign_in_address,
                                                        },
                                                    )}
                                                </span>
                                            </span>
                                        </label>
                                    ))}
                                </fieldset>

                                {signIn === 'password' && (
                                    <>
                                        <div className="grid gap-2">
                                            <Label htmlFor="staff-password">
                                                {t('access.staff.password')}
                                            </Label>
                                            <PasswordInput
                                                id="staff-password"
                                                name="password"
                                                required
                                                autoComplete="new-password"
                                            />
                                            <InputError
                                                message={errors.password}
                                            />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="staff-password-confirmation">
                                                {t(
                                                    'access.staff.password_confirmation',
                                                )}
                                            </Label>
                                            <PasswordInput
                                                id="staff-password-confirmation"
                                                name="password_confirmation"
                                                required
                                                autoComplete="new-password"
                                            />
                                        </div>
                                    </>
                                )}

                                <div className="grid gap-2">
                                    <Label htmlFor="staff-reason">
                                        {t('access.staff.reason')}
                                    </Label>
                                    <ReasonTextarea
                                        context="staff_create"
                                        id="staff-reason"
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
                                    {submitLabel}
                                </Button>
                            </>
                        )}
                    </Form>
                </SectionCard>
            </PageContainer>
        </>
    );
}

PlatformStaffCreate.layout = {
    breadcrumbs: [{ title: 'access.staff.title', href: staffIndex() }],
};
