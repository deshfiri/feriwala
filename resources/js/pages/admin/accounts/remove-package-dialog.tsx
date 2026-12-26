import { Form } from '@inertiajs/react';
import PackageRemovalController from '@/actions/App/Http/Controllers/Admin/PackageRemovalController';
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

/**
 * Taking away the package of a partner still being set up (D109), so another
 * can be assigned or the partner chooses one. A waiver goes with it, so the
 * next package starts from "not paid"; money the partner paid Banij outside
 * the platform is kept, and Banij assigns the next package (owner,
 * 2026-12-26).
 *
 * This window is itself the "Are you sure?": it says what happens, asks why,
 * and its red button acts. No second pop-up on top of it (owner, 2026-12-23).
 */
export default function RemovePackageDialog({
    accountId,
    packageName,
    paidOutside = false,
    open,
    onOpenChange,
}: {
    accountId: string;
    packageName: string | null;
    /** The partner paid Banij outside the platform: that payment is kept. */
    paidOutside?: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('package.remove.title')}</DialogTitle>
                    <DialogDescription>
                        {packageName
                            ? t('package.remove.description', {
                                  package: packageName,
                              })
                            : t('package.remove.warning')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...PackageRemovalController.form(accountId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="remove-package-reason">
                                    {t('package.assign.reason')}
                                </Label>

                                <ReasonTextarea
                                    context="package_assign"
                                    id="remove-package-reason"
                                    name="reason"
                                    rows={3}
                                    required
                                />

                                <InputError message={errors.reason} />
                            </div>

                            <p className="bg-muted border-border rounded-md border px-3 py-2.5 text-sm">
                                {paidOutside
                                    ? t('package.remove.warning_paid_outside')
                                    : t('package.remove.warning')}
                            </p>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('common.actions.cancel')}
                                </Button>

                                <Button
                                    type="submit"
                                    variant="destructive"
                                    disabled={processing}
                                >
                                    {processing && <Spinner />}
                                    {t('package.remove.submit')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
