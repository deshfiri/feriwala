import { useForm } from '@inertiajs/react';
import { useEffect, type FormEvent } from 'react';
import UnfinishedOrderController from '@/actions/App/Http/Controllers/Erp/UnfinishedOrderController';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

export type UnfinishedStorefront = {
    value: string;
    label: string;
    keeps: boolean;
    reminds: boolean;
};

const chosen = (storefronts: UnfinishedStorefront[]) =>
    storefronts.map(({ value, keeps, reminds }) => ({
        id: value,
        keeps,
        reminds,
    }));

/** Each shop's two choices about its unfinished orders (D99). */
export default function UnfinishedSettings({
    open,
    onClose,
    storefronts,
    price,
}: {
    open: boolean;
    onClose: () => void;
    storefronts: UnfinishedStorefront[];
    price: Money;
}) {
    const { t } = useTranslation();
    const form = useForm({ storefronts: chosen(storefronts) });
    const { setData, clearErrors } = form;

    // Opened again, it shows what is kept, not what was left unsaved.
    useEffect(() => {
        if (open) {
            setData({ storefronts: chosen(storefronts) });
            clearErrors();
        }
    }, [open, storefronts, setData, clearErrors]);

    const change = (
        id: string,
        what: Partial<{ keeps: boolean; reminds: boolean }>,
    ) =>
        setData(
            'storefronts',
            form.data.storefronts.map((one) =>
                one.id === id ? { ...one, ...what } : one,
            ),
        );

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.submit(UnfinishedOrderController.settings(), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('unfinished_orders.settings.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('unfinished_orders.settings.description')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={save} className="space-y-5">
                    <ul className="divide-border divide-y">
                        {form.data.storefronts.map((one, at) => (
                            <li
                                key={one.id}
                                className="space-y-3 py-4 first:pt-0"
                            >
                                <p className="font-medium">
                                    {storefronts[at]?.label}
                                </p>
                                <div className="flex items-center gap-2.5">
                                    <Checkbox
                                        id={`keeps-${one.id}`}
                                        checked={one.keeps}
                                        onCheckedChange={(on) =>
                                            change(one.id, {
                                                keeps: on === true,
                                            })
                                        }
                                    />
                                    <Label htmlFor={`keeps-${one.id}`}>
                                        {t('unfinished_orders.settings.keeps')}
                                    </Label>
                                </div>
                                <div className="flex items-start gap-2.5">
                                    <Checkbox
                                        id={`reminds-${one.id}`}
                                        checked={one.keeps && one.reminds}
                                        disabled={!one.keeps}
                                        onCheckedChange={(on) =>
                                            change(one.id, {
                                                reminds: on === true,
                                            })
                                        }
                                        aria-describedby={`reminds-help-${one.id}`}
                                    />
                                    <div className="space-y-1">
                                        <Label htmlFor={`reminds-${one.id}`}>
                                            {t(
                                                'unfinished_orders.settings.reminds',
                                            )}
                                        </Label>
                                        <p
                                            id={`reminds-help-${one.id}`}
                                            className="text-muted-foreground text-xs"
                                        >
                                            {t(
                                                'unfinished_orders.settings.reminds_help',
                                                { price: price.formatted },
                                            )}
                                        </p>
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                    <InputError message={form.errors.storefronts} />
                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
