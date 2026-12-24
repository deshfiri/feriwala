import { Form } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import MoneyInput from '@/components/money-input';
import type { PartnerPayableDetail } from '@/components/partner-payables/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { ReasonContext } from '@/lib/reasons';
import { cancel, lower } from '@/routes/admin/partner-payables';

/**
 * Lowering or cancelling what is still owed on a due Banij added (D122). Only
 * ever less, with a reason; what was already taken stays taken. Cancelling asks
 * "Are you sure?" before it goes.
 */
export default function ManageDue({
    payable,
}: {
    payable: PartnerPayableDetail;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState<'lower' | 'cancel' | null>(null);
    const owed = payable.remaining.formatted;

    return (
        <div className="flex flex-wrap gap-2">
            <Button
                variant="outline"
                onClick={() => setOpen('lower')}
                data-test="lower-due"
            >
                {t('payables.manual.lower_button')}
            </Button>
            <Button
                variant="outline"
                onClick={() => setOpen('cancel')}
                data-test="cancel-due"
            >
                {t('payables.manual.cancel_button')}
            </Button>

            <DueDialog
                open={open === 'lower'}
                onClose={() => setOpen(null)}
                title={t('payables.manual.lower_title')}
                description={t('payables.manual.lower_description', {
                    amount: owed,
                })}
                form={lower.form(payable.id)}
                context="partner_due_lower"
                submit={(processing) => (
                    <Button type="submit" disabled={processing}>
                        {processing && <Spinner />}
                        {t('payables.manual.lower_submit')}
                    </Button>
                )}
            >
                {(errors) => (
                    <MoneyInput
                        id="due-remaining"
                        name="remaining"
                        label={t('payables.manual.remaining')}
                        required
                        error={errors.remaining}
                    />
                )}
            </DueDialog>

            <DueDialog
                open={open === 'cancel'}
                onClose={() => setOpen(null)}
                title={t('payables.manual.cancel_title')}
                description={t('payables.manual.cancel_description', {
                    amount: owed,
                })}
                form={cancel.form(payable.id)}
                context="partner_due_cancel"
                submit={(processing) => (
                    <ConfirmButton
                        type="submit"
                        variant="destructive"
                        disabled={processing}
                        confirm={{
                            description: t(
                                'payables.manual.cancel_description',
                                { amount: owed },
                            ),
                        }}
                    >
                        {t('payables.manual.cancel_submit')}
                    </ConfirmButton>
                )}
            />
        </div>
    );
}

function DueDialog({
    open,
    onClose,
    title,
    description,
    form,
    context,
    submit,
    children,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    description: string;
    form: { action: string; method: 'post' };
    context: ReasonContext;
    submit: (processing: boolean) => ReactNode;
    children?: (errors: Record<string, string | undefined>) => ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="grid gap-4"
                >
                    {({ errors, processing }) => (
                        <>
                            {children?.(errors)}

                            <FormField
                                label={t('payables.manual.reason')}
                                error={errors.reason}
                                hint={t('payables.manual.reason_help')}
                                required
                            >
                                {(field) => (
                                    <ReasonTextarea
                                        context={context}
                                        id={field.id}
                                        name="reason"
                                        rows={3}
                                        minLength={10}
                                        maxLength={1000}
                                        required
                                    />
                                )}
                            </FormField>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onClose}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                {submit(processing)}
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
