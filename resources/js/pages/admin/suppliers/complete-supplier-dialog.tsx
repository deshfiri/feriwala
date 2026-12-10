import { Form } from '@inertiajs/react';
import SupplierCompletionController from '@/actions/App/Http/Controllers/Admin/SupplierCompletionController';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';

/**
 * Completing a Supplier's onboarding by hand and activating it: the same
 * one-click path a Partner account has. One required reason, because it is
 * one decision with recorded effects: contacts confirmed, KYC approved,
 * Supplier activated.
 */
export default function CompleteSupplierDialog({
    supplierId,
    open,
    onOpenChange,
}: {
    supplierId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('supplier.complete.title')}</DialogTitle>
                    <DialogDescription>
                        {t('supplier.complete.description')}
                    </DialogDescription>
                </DialogHeader>

                <p className="text-muted-foreground text-sm">
                    {t('supplier.complete.what_happens')}
                </p>

                <Form
                    {...SupplierCompletionController.form(supplierId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <FormField
                                label={t('supplier.complete.reason')}
                                description={t('supplier.complete.reason_help')}
                                error={errors.reason}
                                required
                            >
                                {(field) => (
                                    <ReasonTextarea
                                        context="supplier_complete"
                                        {...field}
                                        name="reason"
                                        rows={3}
                                        required
                                    />
                                )}
                            </FormField>

                            <SubmitButton
                                processing={processing}
                                data-test="complete-supplier"
                            >
                                {t('supplier.complete.submit')}
                            </SubmitButton>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
