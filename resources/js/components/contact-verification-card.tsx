import { Form } from '@inertiajs/react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import SubmitButton from '@/components/forms/submit-button';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import ReasonTextarea from '@/components/forms/reason-textarea';
import PagedList from '@/components/paged-list';
import PhoneText from '@/components/phone-text';

export type ContactChannelState = {
    /** The address or number itself; null when there is none. */
    contact?: string | null;
    verified: boolean;
    verified_at: string | null;
    by_staff: boolean;
    verified_by: string | null;
    reason: string | null;
    /** How it was verified: mobile code, email code, email link or staff. */
    method?: string | null;
    method_label?: string | null;
    check_method_label?: string | null;
    remarks?: string | null;
};

export type VerificationHistoryEntry = {
    id: number;
    channel: 'email' | 'mobile';
    event: string;
    event_label: string;
    method_label: string | null;
    check_method_label: string | null;
    contact: string | null;
    actor: string | null;
    reason: string | null;
    remarks: string | null;
    has_evidence: boolean;
    evidence_name: string | null;
    at: string;
};

type Channel = 'email' | 'mobile';

export type ContactState = {
    email: ContactChannelState;
    mobile: ContactChannelState;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

type Props = {
    contact: ContactState;
    /** Wayfinder `.form()` results for this identity's endpoints. */
    verifyForm: FormTarget;
    sendLinkForm: FormTarget;
    revokeLinkForm: FormTarget;
    /** Where staff set a password for someone who cannot use the link; omitted where that is not offered. */
    setPasswordForm?: FormTarget;
    canVerify: boolean;
    canManageSetup: boolean;
    /** Separate rights per channel; both default to `canVerify`. */
    canVerifyEmail?: boolean;
    canVerifyMobile?: boolean;
    /** Sending a code the person types themselves. */
    canSendCode?: boolean;
    sendCodeForm?: (channel: Channel) => FormTarget;
    resetForm?: (channel: Channel) => FormTarget;
    /** The verification page, for a channel not yet verified, to copy and send. */
    links?: { email: string | null; mobile: string | null } | null;
    /** How staff may check someone by hand; when given, the dialog asks for it. */
    checkMethods?: { value: string; label: string }[];
    history?: VerificationHistoryEntry[];
    evidenceUrl?: (eventId: number) => string;
    /** Offer "must change at next sign-in" beside setting a password. */
    offersMustChange?: boolean;
};

/**
 * Where an identity's email and mobile stand, with what staff may do about it:
 * confirm a channel by hand, send or revoke the password-setup link and, where
 * offered, set a password for someone who cannot use the link. Staff-only.
 * Every action asks for a reason, which is recorded; no password is ever shown.
 */
export default function ContactVerificationCard({
    contact,
    verifyForm,
    sendLinkForm,
    revokeLinkForm,
    setPasswordForm,
    canVerify,
    canManageSetup,
    canVerifyEmail = canVerify,
    canVerifyMobile = canVerify,
    canSendCode = false,
    sendCodeForm,
    resetForm,
    links = null,
    checkMethods,
    history,
    evidenceUrl,
    offersMustChange = false,
}: Props) {
    const { t, locale } = useTranslation();
    const [confirming, setConfirming] = useState<Channel | null>(null);
    const [resetting, setResetting] = useState<Channel | null>(null);
    const [copied, setCopied] = useState<Channel | null>(null);
    const mayVerify = (channel: Channel) =>
        channel === 'email' ? canVerifyEmail : canVerifyMobile;

    const copyLink = async (channel: Channel) => {
        const link = links?.[channel];

        if (!link) {
            return;
        }

        try {
            await navigator.clipboard.writeText(link);
            setCopied(channel);
        } catch {
            setCopied(null);
        }
    };

    const channels = [
        ['email', contact.email],
        ['mobile', contact.mobile],
    ] as const;

    return (
        <>
            <SectionCard title={t('managed_accounts.contact.title')}>
                <ul className="divide-border divide-y text-sm">
                    {channels.map(([key, state]) => (
                        <li
                            key={key}
                            className="flex flex-wrap items-center gap-3 py-3 first:pt-0 last:pb-0"
                        >
                            <div className="min-w-48 flex-1 space-y-0.5">
                                <p className="text-muted-foreground text-xs">
                                    {t(`managed_accounts.fields.${key}`)}
                                </p>
                                <p className="font-medium break-all">
                                    {key === 'mobile' ? (
                                        <PhoneText
                                            number={state.contact ?? null}
                                            fallback={t(
                                                'account.profile_edit.not_provided',
                                            )}
                                        />
                                    ) : (
                                        (state.contact ??
                                        t('account.profile_edit.not_provided'))
                                    )}
                                </p>
                            </div>

                            <StatusPill
                                tone={
                                    state.verified
                                        ? state.by_staff
                                            ? 'info'
                                            : 'success'
                                        : 'warning'
                                }
                                label={
                                    state.verified
                                        ? state.by_staff
                                            ? t(
                                                  'managed_accounts.contact.by_staff',
                                              )
                                            : t(
                                                  'managed_accounts.contact.verified',
                                              )
                                        : t(
                                              'managed_accounts.contact.not_verified',
                                          )
                                }
                            />

                            {state.verified && state.verified_at && (
                                <span className="text-muted-foreground text-xs">
                                    {new Date(
                                        state.verified_at,
                                    ).toLocaleDateString(locale)}
                                    {state.by_staff && state.verified_by
                                        ? ` · ${state.verified_by}`
                                        : ''}
                                </span>
                            )}

                            {!state.verified && canSendCode && sendCodeForm && (
                                <Form
                                    {...sendCodeForm(key)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <SubmitButton
                                            processing={processing}
                                            variant="outline"
                                            size="sm"
                                            data-test={`send-${key}-code`}
                                        >
                                            {t(
                                                'contact_verification.admin.send_code',
                                            )}
                                        </SubmitButton>
                                    )}
                                </Form>
                            )}

                            {!state.verified && canSendCode && links?.[key] && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => void copyLink(key)}
                                >
                                    {copied === key
                                        ? t(
                                              'contact_verification.admin.link_copied',
                                          )
                                        : t(
                                              'contact_verification.admin.copy_link',
                                          )}
                                </Button>
                            )}

                            {!state.verified && mayVerify(key) && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setConfirming(key)}
                                >
                                    {t('managed_accounts.contact.confirm')}
                                </Button>
                            )}

                            {state.verified && mayVerify(key) && resetForm && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setResetting(key)}
                                >
                                    {t('contact_verification.admin.reset')}
                                </Button>
                            )}

                            {state.verified && state.method_label && (
                                <p className="text-muted-foreground w-full text-xs">
                                    {t('contact_verification.admin.method')}:{' '}
                                    {state.method_label}
                                    {state.check_method_label
                                        ? ` (${state.check_method_label})`
                                        : ''}
                                </p>
                            )}

                            {state.by_staff && state.reason && (
                                <p className="text-muted-foreground w-full text-xs">
                                    {state.reason}
                                    {state.remarks ? ` · ${state.remarks}` : ''}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>

                {canManageSetup && (
                    <div className="mt-4 space-y-3 border-t pt-4">
                        <p className="text-sm font-medium">
                            {t('managed_accounts.contact.setup_title')}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {t('managed_accounts.contact.setup_help')}
                        </p>
                        <ReasonForm
                            target={sendLinkForm}
                            label={t('managed_accounts.send_link')}
                        />
                        <ReasonForm
                            target={revokeLinkForm}
                            label={t('managed_accounts.revoke_link')}
                            variant="outline"
                            asksFirst
                        />
                    </div>
                )}

                {canManageSetup && setPasswordForm && (
                    <div className="mt-4 space-y-3 border-t pt-4">
                        <p className="text-sm font-medium">
                            {t('managed_accounts.contact.password_title')}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {t('managed_accounts.contact.password_help')}
                        </p>
                        <SetPasswordForm
                            target={setPasswordForm}
                            offersMustChange={offersMustChange}
                        />
                    </div>
                )}

                {history && (
                    <VerificationHistory
                        entries={history}
                        evidenceUrl={evidenceUrl}
                    />
                )}
            </SectionCard>

            <Dialog
                open={confirming !== null}
                onOpenChange={(open) => !open && setConfirming(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('managed_accounts.contact.confirm_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('managed_accounts.contact.confirm_help')}
                        </DialogDescription>
                    </DialogHeader>

                    <Form
                        {...verifyForm}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setConfirming(null)}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="channel"
                                    value={confirming ?? ''}
                                />
                                {checkMethods && (
                                    <FormField
                                        label={t(
                                            'contact_verification.admin.check_method',
                                        )}
                                        error={errors.check_method}
                                        required
                                    >
                                        {(field) => (
                                            <select
                                                {...field}
                                                name="check_method"
                                                required
                                                defaultValue=""
                                                className="border-input bg-background h-9 w-full rounded-md border px-2 text-sm"
                                            >
                                                <option value="" disabled>
                                                    {t('common.actions.select')}
                                                </option>
                                                {checkMethods.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                    </FormField>
                                )}
                                <FormField
                                    label={t('managed_accounts.fields.reason')}
                                    error={errors.reason ?? errors.channel}
                                    required
                                >
                                    {(field) => (
                                        <ReasonTextarea
                                            {...field}
                                            context="contact_confirm"
                                            name="reason"
                                            required
                                        />
                                    )}
                                </FormField>
                                {checkMethods && (
                                    <>
                                        <FormField
                                            label={t(
                                                'contact_verification.admin.remarks',
                                            )}
                                            error={errors.remarks}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="remarks"
                                                    maxLength={2000}
                                                    placeholder={t(
                                                        'placeholder.note',
                                                    )}
                                                />
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t(
                                                'contact_verification.admin.evidence',
                                            )}
                                            error={errors.evidence}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    type="file"
                                                    name="evidence"
                                                    accept="image/jpeg,image/png,image/webp,application/pdf"
                                                />
                                            )}
                                        </FormField>
                                        <label className="flex items-start gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                name="confirm"
                                                value="1"
                                                required
                                                className="mt-0.5"
                                            />
                                            <span>
                                                {t(
                                                    'contact_verification.admin.confirm',
                                                )}
                                            </span>
                                        </label>
                                        {errors.confirm && (
                                            <p className="text-destructive text-xs">
                                                {errors.confirm}
                                            </p>
                                        )}
                                    </>
                                )}
                                <SubmitButton processing={processing}>
                                    {t('managed_accounts.contact.confirm')}
                                </SubmitButton>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={resetting !== null}
                onOpenChange={(open) => !open && setResetting(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('contact_verification.admin.reset_title', {
                                channel: resetting
                                    ? t(
                                          `contact_verification.channels.${resetting}`,
                                      )
                                    : '',
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('contact_verification.admin.reset_help')}
                        </DialogDescription>
                    </DialogHeader>
                    {resetting && resetForm && (
                        <Form
                            {...resetForm(resetting)}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setResetting(null)}
                            className="space-y-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormField
                                        label={t(
                                            'managed_accounts.fields.reason',
                                        )}
                                        error={errors.reason}
                                        required
                                    >
                                        {(field) => (
                                            <ReasonTextarea
                                                {...field}
                                                context="contact_confirm"
                                                name="reason"
                                                required
                                            />
                                        )}
                                    </FormField>
                                    <SubmitButton
                                        processing={processing}
                                        variant="destructive"
                                    >
                                        {t('contact_verification.admin.reset')}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Every code sent, verification, reset and change, newest first. */
function VerificationHistory({
    entries,
    evidenceUrl,
}: {
    entries: VerificationHistoryEntry[];
    evidenceUrl?: (eventId: number) => string;
}) {
    const { t, locale } = useTranslation();

    return (
        <div className="mt-4 space-y-2 border-t pt-4">
            <p className="text-sm font-medium">
                {t('contact_verification.admin.history')}
            </p>
            {entries.length === 0 ? (
                <p className="text-muted-foreground text-xs">
                    {t('contact_verification.admin.history_empty')}
                </p>
            ) : (
                <PagedList items={entries} pageKey="verification_page" bleed>
                    {(rows) => (
                        <ul className="space-y-2 text-xs">
                            {rows.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="border-border flex flex-wrap gap-x-2 gap-y-0.5 border-l-2 pl-2"
                                >
                                    <span className="font-medium">
                                        {t(
                                            `contact_verification.channels.${entry.channel}`,
                                        )}
                                        {' · '}
                                        {entry.event_label}
                                    </span>
                                    {entry.method_label && (
                                        <span className="text-muted-foreground">
                                            {entry.method_label}
                                            {entry.check_method_label
                                                ? ` (${entry.check_method_label})`
                                                : ''}
                                        </span>
                                    )}
                                    {entry.contact && (
                                        <span className="text-muted-foreground font-mono">
                                            {entry.contact}
                                        </span>
                                    )}
                                    <span className="text-muted-foreground">
                                        {new Date(entry.at).toLocaleString(
                                            locale,
                                        )}
                                        {entry.actor
                                            ? ` · ${t('contact_verification.admin.by')} ${entry.actor}`
                                            : ''}
                                    </span>
                                    {(entry.reason || entry.remarks) && (
                                        <span className="text-muted-foreground w-full">
                                            {[entry.reason, entry.remarks]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    )}
                                    {entry.has_evidence && evidenceUrl && (
                                        <a
                                            href={evidenceUrl(entry.id)}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-primary underline"
                                        >
                                            {entry.evidence_name ??
                                                t(
                                                    'contact_verification.admin.evidence',
                                                )}
                                        </a>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </PagedList>
            )}
        </div>
    );
}

function SetPasswordForm({
    target,
    offersMustChange = false,
}: {
    target: FormTarget;
    offersMustChange?: boolean;
}) {
    const { t } = useTranslation();
    const [resets, setResets] = useState(0);

    return (
        <Form
            {...target}
            options={{ preserveScroll: true }}
            resetOnSuccess
            // The password boxes keep their own state; a new key clears them.
            onSuccess={() => setResets((count) => count + 1)}
            className="space-y-3"
        >
            {({ processing, errors }) => (
                <>
                    <PasswordGeneratorField key={resets} errors={errors} />
                    <FormField
                        label={t('managed_accounts.fields.reason')}
                        error={errors.reason}
                        required
                    >
                        {(field) => (
                            <ReasonTextarea
                                {...field}
                                context="set_password"
                                name="reason"
                                required
                            />
                        )}
                    </FormField>
                    {offersMustChange && (
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="hidden"
                                name="must_change_password"
                                value="0"
                            />
                            <input
                                type="checkbox"
                                name="must_change_password"
                                value="1"
                                defaultChecked
                            />
                            {t('supplier.onboarding.must_change_password')}
                        </label>
                    )}
                    <SubmitButton processing={processing}>
                        {t('managed_accounts.set_password')}
                    </SubmitButton>
                </>
            )}
        </Form>
    );
}

function ReasonForm({
    target,
    label,
    variant = 'default',
    asksFirst = false,
}: {
    target: FormTarget;
    label: string;
    variant?: 'default' | 'outline';
    /** Ask "Are you sure?" before submitting: for undoing something, like revoking a link. */
    asksFirst?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...target}
            options={{ preserveScroll: true }}
            className="flex flex-wrap items-end gap-2"
        >
            {({ processing, errors }) => (
                <>
                    <FormField
                        label={t('managed_accounts.fields.reason')}
                        error={errors.reason}
                        className="min-w-48 flex-1"
                        required
                    >
                        {(field) => (
                            <ReasonTextarea
                                {...field}
                                context="set_password"
                                name="reason"
                                required
                            />
                        )}
                    </FormField>
                    {asksFirst ? (
                        <ConfirmButton
                            type="submit"
                            variant={variant}
                            disabled={processing}
                            aria-busy={processing || undefined}
                            className="gap-2 max-sm:w-full"
                            confirm={{ confirmLabel: label }}
                        >
                            {processing && <Spinner className="size-3.5" />}
                            {label}
                        </ConfirmButton>
                    ) : (
                        <SubmitButton
                            processing={processing}
                            variant={variant}
                            // On a phone the form's own button spans it, as
                            // "Set password" below does.
                            className="max-sm:w-full"
                        >
                            {label}
                        </SubmitButton>
                    )}
                </>
            )}
        </Form>
    );
}
