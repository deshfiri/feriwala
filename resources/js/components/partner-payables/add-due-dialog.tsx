import { Form, router } from '@inertiajs/react';
import { useState } from 'react';
import { Plus } from '@/components/icons';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SearchSelect from '@/components/forms/search-select';
import MoneyInput from '@/components/money-input';
import type { DuePartnerOption } from '@/components/partner-payables/types';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { store } from '@/routes/admin/partner-payables';
import { uuid } from '@/lib/uuid';

/**
 * Adding a due for any Partner by hand (D122): who, how much, why, and an
 * optional reference of Banij's own. The Partner reads the reason.
 *
 * The list of Partners is asked for only when the form opens. Each opening
 * carries its own key, so pressing Add twice adds one due. The server asks for
 * a confirmed password first, over this page, and then sends it as it was.
 */
export default function AddDueButton({
    partners,
}: {
    /** Absent until the form first opens. */
    partners: DuePartnerOption[] | undefined;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [account, setAccount] = useState('');
    const [attempt, setAttempt] = useState(() => uuid());

    const show = () => {
        setAccount('');
        setAttempt(uuid());
        setOpen(true);

        if (partners === undefined) {
            router.reload({ only: ['partners'] });
        }
    };

    return (
        <>
            <Button onClick={show} data-test="add-due">
                <Plus />
                {t('payables.manual.add_button')}
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="flex flex-col sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {t('payables.manual.add_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('payables.manual.add_description')}
                        </DialogDescription>
                    </DialogHeader>

                    <Form
                        {...store.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                        className="flex min-h-0 flex-col gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="-mx-6 -my-1 min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-1">
                                    <input
                                        type="hidden"
                                        name="idempotency_key"
                                        value={attempt}
                                    />
                                    <input
                                        type="hidden"
                                        name="account"
                                        value={account}
                                    />

                                    <FormField
                                        label={t('payables.manual.partner')}
                                        error={errors.account}
                                        required
                                    >
                                        {(field) => (
                                            <SearchSelect
                                                id={field.id}
                                                value={account}
                                                options={(partners ?? []).map(
                                                    (partner) => ({
                                                        id: partner.id,
                                                        label: partner.label,
                                                        note:
                                                            partner.note ??
                                                            undefined,
                                                        words: partner.words,
                                                    }),
                                                )}
                                                onSelect={(option) =>
                                                    setAccount(option.id)
                                                }
                                                placeholder={t(
                                                    partners === undefined
                                                        ? 'payables.manual.partners_loading'
                                                        : 'payables.manual.partner_placeholder',
                                                )}
                                                loading={partners === undefined}
                                                invalid={Boolean(
                                                    errors.account,
                                                )}
                                            />
                                        )}
                                    </FormField>

                                    <MoneyInput
                                        id="due-amount"
                                        name="amount"
                                        label={t('payables.manual.amount')}
                                        required
                                        error={errors.amount}
                                    />

                                    <FormField
                                        label={t('payables.manual.reason')}
                                        error={errors.reason}
                                        hint={t('payables.manual.reason_help')}
                                        required
                                    >
                                        {(field) => (
                                            <ReasonTextarea
                                                context="partner_due_add"
                                                id={field.id}
                                                name="reason"
                                                rows={3}
                                                minLength={10}
                                                maxLength={1000}
                                                required
                                            />
                                        )}
                                    </FormField>

                                    <FormField
                                        label={t(
                                            'payables.manual.staff_reference',
                                        )}
                                        error={errors.staff_reference}
                                    >
                                        {(field) => (
                                            <Input
                                                id={field.id}
                                                name="staff_reference"
                                                maxLength={64}
                                                autoComplete="off"
                                                placeholder={t(
                                                    'placeholder.reference',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                </div>

                                <DialogFooter className="gap-2 sm:gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setOpen(false)}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={processing || account === ''}
                                        data-test="add-due-submit"
                                    >
                                        {processing && <Spinner />}
                                        {t('payables.manual.submit')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </>
    );
}
