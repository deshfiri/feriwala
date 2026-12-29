import { Form } from '@inertiajs/react';
import { useState } from 'react';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type DialogProps = {
    supplierId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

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
                            <ReasonField error={errors.reason} />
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

function ReasonField({ error }: { error?: string }) {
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
                    context="set_password"
                    name="reason"
                    required
                />
            )}
        </FormField>
    );
}
