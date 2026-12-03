import { Form } from '@inertiajs/react';
import StockAllocationController from '@/actions/App/Http/Controllers/Admin/StockAllocationController';
import ConfirmButton from '@/components/confirm/confirm-button';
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

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Giving everything several allocations still hold back to available at once.
 *
 * The server releases each selected allocation in full, one at a time under the
 * item's row lock, and reports how many it could not release.
 */
export default function BulkReleaseAllocationsDialog({
    allocations,
    onClose,
    onReleased,
}: {
    allocations: string[] | null;
    onClose: () => void;
    onReleased: () => void;
}) {
    const { t } = useTranslation();
    const count = allocations?.length ?? 0;

    return (
        <Dialog
            open={allocations !== null}
            onOpenChange={(next) => !next && onClose()}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                {allocations && (
                    <>
                        <DialogHeader>
                            <DialogTitle>
                                {t('inventory.allocations.bulk_release_title', {
                                    count,
                                })}
                            </DialogTitle>
                            <DialogDescription>
                                {t(
                                    'inventory.allocations.bulk_release_description',
                                )}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...StockAllocationController.bulkRelease.form()}
                            transform={(data) => ({ ...data, allocations })}
                            options={{ preserveScroll: true }}
                            onSuccess={() => {
                                onReleased();
                                onClose();
                            }}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="bulk-release-reason">
                                            {t('inventory.allocations.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="stock_release"
                                            id="bulk-release-reason"
                                            name="reason"
                                            rows={3}
                                            minLength={10}
                                            maxLength={1000}
                                            required
                                            className={controlClass}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'inventory.allocations.reason_help',
                                            )}
                                        </p>
                                        <InputError message={errors.reason} />
                                        <InputError
                                            message={errors.allocations}
                                        />
                                    </div>

                                    <DialogFooter>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={onClose}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <ConfirmButton
                                            type="submit"
                                            disabled={processing}
                                            confirm={{
                                                description: t(
                                                    'inventory.allocations.bulk_release_confirm',
                                                    { count },
                                                ),
                                                confirmLabel: t(
                                                    'inventory.allocations.release_submit',
                                                ),
                                            }}
                                        >
                                            {processing && <Spinner />}
                                            {t(
                                                'inventory.allocations.release_submit',
                                            )}
                                        </ConfirmButton>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
