import { Form } from '@inertiajs/react';
import type { FormComponentRef } from '@inertiajs/core';
import { useRef } from 'react';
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
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';

/**
 * Taking away the package of a partner still being set up (D109), so another
 * can be assigned or the partner chooses one. The payment decision that went
 * with it goes too: the next package starts from "the partner pays".
 *
 * Asks why, then "Are you sure?", and only then sends the form, from here
 * rather than by clicking its button again, so the confirmation cannot lose it.
 */
export default function RemovePackageDialog({
    accountId,
    packageName,
    open,
    onOpenChange,
}: {
    accountId: string;
    packageName: string | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const form = useRef<FormComponentRef>(null);
    const element = useRef<HTMLDivElement>(null);

    const send = async () => {
        const node = element.current?.closest('form');

        if (node && !node.reportValidity()) {
            return;
        }

        if (
            await confirm({
                title: t('package.remove.confirm_title'),
                description: t('package.remove.warning'),
                confirmLabel: t('package.remove.submit'),
            })
        ) {
            form.current?.submit();
        }
    };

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
                    ref={form}
                    {...PackageRemovalController.form(accountId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                >
                    {({ errors, processing }) => (
                        <div ref={element} className="space-y-4">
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
                                {t('package.remove.warning')}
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
                                    type="button"
                                    variant="destructive"
                                    disabled={processing}
                                    onClick={() => void send()}
                                >
                                    {processing && <Spinner />}
                                    {t('package.remove.submit')}
                                </Button>
                            </DialogFooter>
                        </div>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
