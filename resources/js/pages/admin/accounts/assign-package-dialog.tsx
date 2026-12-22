import { Form } from '@inertiajs/react';
import { useState } from 'react';
import PackageAssignmentController from '@/actions/App/Http/Controllers/Admin/PackageAssignmentController';
import ConfirmButton from '@/components/confirm/confirm-button';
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
import { useTranslation } from '@/hooks/use-translation';

export type AssignablePackage = { slug: string; name: string };

type PaymentChoice = 'due' | 'waived';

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
 * For a partner still being set up (D103) it asks something else: the package
 * they will be activated on, and whether they still pay for it or Banij waives
 * the payment. No dates there: the term starts when the account is approved.
 * Waiving is offered only to someone who may decide an activation, and asks
 * "Are you sure?" like any money Banij lets go.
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
    const [payment, setPayment] = useState<PaymentChoice>('due');

    const today = new Date().toISOString().slice(0, 10);
    const waiving = onboarding && payment === 'waived';
    const choices: PaymentChoice[] = canWaivePayment
        ? ['due', 'waived']
        : ['due'];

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
                    {...PackageAssignmentController.form(accountId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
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
                                            className="flex items-start gap-2 text-sm"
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

                            {/* A paid package is a sale, never a promotion. */}
                            {(!onboarding || waiving) && (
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

                                {waiving ? (
                                    <ConfirmButton
                                        type="submit"
                                        disabled={processing}
                                        confirm={{
                                            title: t(
                                                'package.assign.onboarding.confirm_title',
                                            ),
                                            description: t(
                                                'package.assign.onboarding.warning_waived',
                                            ),
                                            confirmLabel: t(
                                                'package.assign.submit',
                                            ),
                                        }}
                                    >
                                        {processing && <Spinner />}
                                        {t('package.assign.submit')}
                                    </ConfirmButton>
                                ) : (
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('package.assign.submit')}
                                    </Button>
                                )}
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
