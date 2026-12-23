import { Form } from '@inertiajs/react';
import type { FormComponentRef } from '@inertiajs/core';
import { useRef, useState } from 'react';
import PackageAssignmentController from '@/actions/App/Http/Controllers/Admin/PackageAssignmentController';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type AssignablePackage = { slug: string; name: string };

/** due: the partner pays · paid: already paid outside the platform · waived: free. */
type PaymentChoice = 'due' | 'paid' | 'waived';

/**
 * Giving an account a package without a sale (§8.3, §32.2).
 *
 * The consequence is stated before the button, because "assign" reads like a
 * setting and behaves like handing a business real entitlement for nothing —
 * and it replaces whatever term they are on.
 *
 * The dates are asked for rather than derived: §8.3 makes the effective date
 * something an administrator configures, and a promotion runs for its
 * promotion rather than for whatever the package's validity happens to say.
 *
 * For a partner still being set up (D109) it asks something else: the package
 * they will be activated on, and how it is paid for. The partner pays; they
 * already paid Banij outside the platform; or Banij gives it free. The last
 * two skip the payment step for the partner, are offered only to someone who
 * may decide an activation, and ask "Are you sure?" first. No dates there:
 * the term starts when the account is approved.
 *
 * The form is sent from here once confirmed, never by clicking its button a
 * second time: a confirmation opened over this dialog must not be able to
 * lose the submission.
 *
 * The reason goes to the audit trail and is never shown to the account (§7.3).
 */
export default function AssignPackageDialog({
    accountId,
    packages,
    open,
    onOpenChange,
    onboarding = false,
    canWaivePayment = false,
}: {
    accountId: string;
    packages: AssignablePackage[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The account is still being set up: ask about the payment, not dates. */
    onboarding?: boolean;
    canWaivePayment?: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const form = useRef<FormComponentRef>(null);
    const element = useRef<HTMLDivElement>(null);
    const [payment, setPayment] = useState<PaymentChoice>('due');

    const today = new Date().toISOString().slice(0, 10);
    const choices: PaymentChoice[] = canWaivePayment
        ? ['due', 'paid', 'waived']
        : ['due'];
    const noPayment = onboarding && payment !== 'due';

    const send = async () => {
        // The browser's own checks first: a required field left empty is
        // pointed out here, before anything is asked or sent.
        const node = element.current?.closest('form');

        if (node && !node.reportValidity()) {
            return;
        }

        if (
            noPayment &&
            !(await confirm({
                title: t(`package.assign.onboarding.confirm_${payment}`),
                description: t(`package.assign.onboarding.warning_${payment}`),
                confirmLabel: t('package.assign.submit'),
            }))
        ) {
            return;
        }

        form.current?.submit();
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('package.assign.title')}</DialogTitle>
                    <DialogDescription>
                        {onboarding
                            ? t('package.assign.onboarding.description')
                            : t('package.assign.description')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    ref={form}
                    {...PackageAssignmentController.form(accountId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <div ref={element} className="space-y-4">
                            <div className="grid gap-2">
                                <Label htmlFor="assign-package">
                                    {t('package.assign.package')}
                                </Label>

                                <NativeSelect
                                    id="assign-package"
                                    name="package"
                                    required
                                >
                                    {packages.map((option) => (
                                        <option
                                            key={option.slug}
                                            value={option.slug}
                                        >
                                            {option.name}
                                        </option>
                                    ))}
                                </NativeSelect>

                                <InputError message={errors.package} />
                            </div>

                            {onboarding ? (
                                <fieldset className="grid gap-2">
                                    <legend className="mb-2 text-sm font-medium">
                                        {t('package.assign.onboarding.payment')}
                                    </legend>

                                    {choices.map((choice) => (
                                        <label
                                            key={choice}
                                            className={cn(
                                                'border-border flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors',
                                                payment === choice &&
                                                    'border-brand bg-brand-subtle',
                                            )}
                                        >
                                            <input
                                                type="radio"
                                                name="payment"
                                                value={choice}
                                                checked={payment === choice}
                                                onChange={() =>
                                                    setPayment(choice)
                                                }
                                                className="accent-brand mt-0.5 size-4"
                                            />
                                            <span>
                                                {t(
                                                    `package.assign.onboarding.payment_${choice}`,
                                                )}
                                            </span>
                                        </label>
                                    ))}

                                    <InputError message={errors.payment} />
                                </fieldset>
                            ) : (
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="assign-starts">
                                            {t('package.assign.starts_at')}
                                        </Label>
                                        <DateField
                                            id="assign-starts"
                                            name="starts_at"
                                            required
                                            defaultValue={today}
                                        />
                                        <InputError
                                            message={errors.starts_at}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="assign-expires">
                                            {t('package.assign.expires_at')}
                                        </Label>
                                        <DateField
                                            id="assign-expires"
                                            name="expires_at"
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t('package.assign.expires_help')}
                                        </p>
                                        <InputError
                                            message={errors.expires_at}
                                        />
                                    </div>
                                </div>
                            )}

                            <div className="grid gap-2">
                                <Label htmlFor="assign-reason">
                                    {t('package.assign.reason')}
                                </Label>

                                <ReasonTextarea
                                    context="package_assign"
                                    id="assign-reason"
                                    name="reason"
                                    rows={3}
                                    required
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                />

                                <p className="text-muted-foreground text-xs">
                                    {t('package.assign.reason_help')}
                                </p>

                                <InputError message={errors.reason} />
                            </div>

                            {/* A package the partner pays for is a sale, never a promotion. */}
                            {(!onboarding || payment === 'waived') && (
                                <label className="flex items-start gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="promotional"
                                        value="1"
                                        className="accent-brand mt-0.5"
                                    />
                                    <span>
                                        {t('package.assign.promotional')}
                                    </span>
                                </label>
                            )}

                            <p className="bg-muted border-border rounded-md border px-3 py-2.5 text-sm">
                                {onboarding
                                    ? t(
                                          `package.assign.onboarding.warning_${payment}`,
                                      )
                                    : t('package.assign.warning')}
                            </p>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('common.actions.cancel')}
                                </Button>

                                {/* Not a submit button: the form is sent
                                    only by `send`, after its checks. */}
                                <Button
                                    type="button"
                                    disabled={processing}
                                    onClick={() => void send()}
                                >
                                    {processing && <Spinner />}
                                    {t('package.assign.submit')}
                                </Button>
                            </DialogFooter>
                        </div>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
