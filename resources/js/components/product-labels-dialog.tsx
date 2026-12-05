import { router } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import ProductLabelPill from '@/components/product-label-pill';
import type { ProductLabel } from '@/components/product-label-pill';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The labels on one product (D52): tick up to `most`, save, and the storefront
 * shows them on the product's card. Saved whole.
 */
export default function ProductLabelsDialog({
    product,
    labels,
    chosen,
    most,
    saveUrl,
    onClose,
}: {
    product: string;
    labels: ProductLabel[];
    /** The public ids of the labels on it now. */
    chosen: string[];
    most: number;
    saveUrl: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [picked, setPicked] = useState<string[]>(chosen);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const toggle = (id: string, on: boolean) =>
        setPicked((current) =>
            on ? [...current, id] : current.filter((item) => item !== id),
        );

    const save = () =>
        router.put(
            saveUrl,
            { labels: picked },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onClose,
                onError: (errors) =>
                    setError(errors.labels ?? Object.values(errors)[0]),
            },
        );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle className="line-clamp-2 break-words">
                        {t('website_home.ui.assign.title', { product })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('website_home.ui.assign.hint', {
                            most: String(most),
                        })}
                    </DialogDescription>
                </DialogHeader>

                {labels.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('website_home.ui.assign.none')}
                    </p>
                ) : (
                    <ul className="max-h-80 space-y-1 overflow-y-auto">
                        {labels.map((label) => {
                            const on = picked.includes(label.id);

                            return (
                                <li key={label.id}>
                                    <label className="hover:bg-muted/50 flex cursor-pointer items-center gap-3 rounded-md px-2 py-1.5">
                                        <Checkbox
                                            checked={on}
                                            disabled={
                                                !on && picked.length >= most
                                            }
                                            onCheckedChange={(next) =>
                                                toggle(label.id, next === true)
                                            }
                                        />
                                        <ProductLabelPill
                                            name={label.name}
                                            background={label.background}
                                            color={label.color}
                                        />
                                    </label>
                                </li>
                            );
                        })}
                    </ul>
                )}

                <InputError message={error} />

                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('website_home.ui.labels.cancel')}
                    </Button>
                    <Button type="button" onClick={save} disabled={saving}>
                        {saving && <Spinner />}
                        {t('website_home.ui.assign.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
