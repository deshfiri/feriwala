import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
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
import { useTranslation } from '@/hooks/use-translation';

/**
 * A button for something that changes live stores: says what will happen and
 * asks for a fresh code from the two-step app before it does.
 */
export default function CodeButton({
    url,
    body = {},
    what,
    onDone,
    children,
    ...button
}: {
    url: string;
    body?: Record<string, string | string[]>;
    /** What will happen, in words. */
    what: string;
    /** After it was done: clear a selection, say. */
    onDone?: () => void;
    children: ReactNode;
} & Omit<ComponentProps<typeof Button>, 'onClick' | 'type'>) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const change = (next: boolean) => {
        setOpen(next);
        setCode('');
        setErrors({});
    };

    const send = (event: FormEvent) => {
        event.preventDefault();
        router.post(
            url,
            { ...body, code },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => {
                    change(false);
                    onDone?.();
                },
                onError: (refused) => {
                    setErrors(refused as Record<string, string>);
                    setCode('');
                },
            },
        );
    };

    return (
        <>
            <Button {...button} type="button" onClick={() => change(true)}>
                {children}
            </Button>
            <Dialog open={open} onOpenChange={change}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={send} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>
                                {t('store_updates.code_title')}
                            </DialogTitle>
                            <DialogDescription>{what}</DialogDescription>
                        </DialogHeader>
                        <FormField
                            label={t('store_updates.code_label')}
                            error={
                                errors.code ?? errors.action ?? errors.website
                            }
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    value={code}
                                    onChange={(event) =>
                                        setCode(event.target.value)
                                    }
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    maxLength={20}
                                    required
                                    autoFocus
                                />
                            )}
                        </FormField>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => change(false)}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <SubmitButton processing={busy}>
                                {children}
                            </SubmitButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
