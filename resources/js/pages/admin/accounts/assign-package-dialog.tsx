import { Form } from '@inertiajs/react';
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
import { useTranslation } from '@/hooks/use-translation';

export type AssignablePackage = { slug: string; name: string };

/**
 * Giving an account a package (§8.3, §32.2).
 *
 * For an active account: a package without a sale, with the dates it runs
 * between, replacing the term it is on.
 *
 * For a partner still being set up (D109): the package they will be activated
 * on, and one plain question, paid or not paid (owner, 2026-12-23). Paid: the
 * partner skips the payment step. Not paid: they are asked to pay. Nothing is
 * chosen for you, so the answer is always a deliberate one. "Paid" is offered
 * only to someone who may decide an activation. No dates: the term starts
 * when the account is approved.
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
    paymentKept = false,
}: {
    accountId: string;
    packages: AssignablePackage[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The account is still being set up: ask paid or not paid, not dates. */
    onboarding?: boolean;
    /** May record the package as paid (the activation decision's authority). */
    canWaivePayment?: boolean;
    /**
     * The partner paid Banij outside the platform for a package that was
     * removed: that payment is kept, so this one can only be "Paid".
     */
    paymentKept?: boolean;
}) {
    const { t } = useTranslation();

    const today = new Date().toISOString().slice(0, 10);
    const choices = paymentKept
        ? (['paid'] as const)
        : canWaivePayment
          ? (['paid', 'due'] as const)
          : (['due'] as const);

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

                                    {/* One thin line: Paid · Not paid (owner, 2026-12-23). */}
                                    <div className="grid grid-cols-2 gap-2">
                                        {choices.map((choice) => (
                                            <label
                                                key={choice}
                                                title={t(
                                                    `package.assign.onboarding.payment_${choice}_help`,
                                                )}
                                                className="border-border has-checked:border-brand has-checked:bg-brand-subtle flex h-9 cursor-pointer items-center gap-2 rounded-lg border px-3 text-sm font-medium transition-colors"
                                            >
                                                <input
                                                    type="radio"
                                                    name="payment"
                                                    value={choice}
                                                    defaultChecked={paymentKept}
                                                    required
                                                    className="accent-brand size-4"
                                                />
                                                {t(
                                                    `package.assign.onboarding.payment_${choice}`,
                                                )}
                                            </label>
                                        ))}
                                    </div>

                                    {paymentKept && (
                                        <p className="bg-muted border-border rounded-md border px-3 py-2.5 text-sm">
                                            {t(
                                                'package.assign.onboarding.payment_kept',
                                            )}
                                        </p>
                                    )}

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
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                />

                                <InputError message={errors.reason} />
                            </div>

                            {!onboarding && (
                                <p className="bg-muted border-border rounded-md border px-3 py-2.5 text-sm">
                                    {t('package.assign.warning')}
                                </p>
                            )}

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('common.actions.cancel')}
                                </Button>

                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('package.assign.submit')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
