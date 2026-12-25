import { Form } from '@inertiajs/react';
import { useState } from 'react';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { store as reactivation } from '@/routes/admin/suppliers/reactivation';
import { store as suspension } from '@/routes/admin/suppliers/suspension';

type DialogProps = {
    supplierId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/**
 * Suspending a vendor, or bringing a suspended one back (D128): the same
 * decision and fields the page used to keep open, now asked in a pop-up.
 * The reason is the record; the note is what the vendor reads.
 */
export function VendorStatusDialog({
    supplierId,
    mode,
    open,
    onOpenChange,
}: DialogProps & { mode: 'suspend' | 'reactivate' }) {
    const { t } = useTranslation();
    const suspending = mode === 'suspend';
    const label = t(
        suspending
            ? 'supplier.admin.suppliers.suspend'
            : 'supplier.admin.suppliers.reactivate',
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            suspending
                                ? 'account.suspension.suspend_title'
                                : 'account.suspension.reactivate_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t('account.status_card.help')}
                    </DialogDescription>
                </DialogHeader>
                <Form
                    {...(suspending
                        ? suspension.form(supplierId)
                        : reactivation.form(supplierId))}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <ReasonField
                                error={errors.reason}
                                context={
                                    suspending
                                        ? 'account_suspend'
                                        : 'account_reactivate'
                                }
                            />
                            <FormField
                                label={t('supplier.admin.suppliers.note')}
                                error={errors.note}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="note"
                                        maxLength={1000}
                                    />
                                )}
                            </FormField>
                            <Footer
                                onCancel={() => onOpenChange(false)}
                                processing={processing}
                                label={label}
                                destructive={suspending}
                                test={`vendor-${mode}-submit`}
                            />
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

/** Closing a vendor account for good (D128): asked in a pop-up, then confirmed. */
export function VendorDeactivateDialog({
    supplierId,
    open,
    onOpenChange,
}: DialogProps) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('supplier.onboarding.deactivate_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('supplier.onboarding.deactivate_help')}
                    </DialogDescription>
                </DialogHeader>
                <Form
                    {...ManagedSupplierController.deactivate.form(supplierId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <ReasonField
                                error={errors.reason}
                                context="account_suspend"
                            />
                            <FormField
                                label={t(
                                    'supplier.onboarding.note_to_supplier',
                                )}
                                error={errors.note}
                            >
                                {(field) => <Input {...field} name="note" />}
                            </FormField>
                            <Footer
                                onCancel={() => onOpenChange(false)}
                                processing={processing}
                                label={t('supplier.onboarding.deactivate')}
                                destructive
                                test="vendor-deactivate-submit"
                            />
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Setting a vendor's password, handed over in person, or only requiring a new
 * one at the next sign-in (D128): the two forms the Access tab kept open, now
 * one pop-up each. Passwords are never shown or sent back.
 */
export function VendorPasswordDialog({
    supplierId,
    mode,
    open,
    onOpenChange,
}: DialogProps & { mode: 'set' | 'require' }) {
    const { t } = useTranslation();
    const [mustChange, setMustChange] = useState(true);
    const setting = mode === 'set';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            setting
                                ? 'supplier.onboarding.set_password'
                                : 'supplier.onboarding.require_change',
                        )}
                    </DialogTitle>
                </DialogHeader>
                <Form
                    {...ManagedSupplierController.setPassword.form(supplierId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            {setting ? (
                                <>
                                    <PasswordGeneratorField errors={errors} />
                                    <div className="flex items-start gap-2">
                                        <Checkbox
                                            id="vendor-must-change"
                                            checked={mustChange}
                                            onCheckedChange={(value) =>
                                                setMustChange(value === true)
                                            }
                                        />
                                        <Label
                                            htmlFor="vendor-must-change"
                                            className="text-sm leading-snug font-normal"
                                        >
                                            {t(
                                                'supplier.onboarding.must_change_password',
                                            )}
                                        </Label>
                                        <input
                                            type="hidden"
                                            name="must_change_password"
                                            value={mustChange ? '1' : '0'}
                                        />
                                    </div>
                                </>
                            ) : (
                                <input
                                    type="hidden"
                                    name="only_require_change"
                                    value="1"
                                />
                            )}
                            <ReasonField
                                error={errors.reason}
                                context="set_password"
                            />
                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <SubmitButton processing={processing}>
                                    {t(
                                        setting
                                            ? 'managed_accounts.set_password'
                                            : 'supplier.onboarding.require_change',
                                    )}
                                </SubmitButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function ReasonField({
    error,
    context,
}: {
    error?: string;
    context: 'account_suspend' | 'account_reactivate' | 'set_password';
}) {
    const { t } = useTranslation();

    return (
        <FormField
            label={t('supplier.admin.suppliers.reason')}
            error={error}
            required
        >
            {(field) => (
                <ReasonTextarea
                    {...field}
                    context={context}
                    name="reason"
                    required
                />
            )}
        </FormField>
    );
}

function Footer({
    onCancel,
    processing,
    label,
    destructive = false,
    test,
}: {
    onCancel: () => void;
    processing: boolean;
    label: string;
    destructive?: boolean;
    test: string;
}) {
    const { t } = useTranslation();

    return (
        <DialogFooter className="gap-2 sm:gap-2">
            <Button type="button" variant="ghost" onClick={onCancel}>
                {t('common.actions.cancel')}
            </Button>
            {destructive ? (
                // Suspending and closing ask "Are you sure?" first.
                <ConfirmButton
                    type="submit"
                    variant="destructive"
                    disabled={processing}
                    aria-busy={processing || undefined}
                    confirm={{ confirmLabel: label }}
                    data-test={test}
                >
                    {processing && <Spinner className="size-3.5" />}
                    {label}
                </ConfirmButton>
            ) : (
                <SubmitButton processing={processing} data-test={test}>
                    {label}
                </SubmitButton>
            )}
        </DialogFooter>
    );
}
