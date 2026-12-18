import { router } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { ShieldCheck, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * A button for something that changes live stores: says what will happen and
 * asks for a fresh code from the two-step app before it does — in the same six
 * boxes as signing in (owner, 2026-12-18).
 *
 * With `icon`, it is a round icon button with its words in a tooltip, for a
 * table row where a line of words would crowd the store's own.
 */
export default function CodeButton({
    url,
    body = {},
    what,
    onDone,
    icon: Icon,
    label,
    children,
    className,
    ...button
}: {
    url: string;
    body?: Record<string, string | string[]>;
    /** What will happen, in words. */
    what: string;
    /** After it was done: clear a selection, say. */
    onDone?: () => void;
    /** A round icon button instead of words; `label` says what it does. */
    icon?: LucideIcon;
    label?: string;
    children?: ReactNode;
} & Omit<ComponentProps<typeof Button>, 'onClick' | 'type' | 'children'>) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const words = label ?? children;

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

    const trigger = Icon ? (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    {...button}
                    type="button"
                    size="icon"
                    variant={button.variant ?? 'outline'}
                    aria-label={label}
                    className={cn('size-8 rounded-full', className)}
                    onClick={() => change(true)}
                >
                    <Icon aria-hidden="true" className="size-4" />
                </Button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    ) : (
        <Button
            {...button}
            type="button"
            className={className}
            onClick={() => change(true)}
        >
            {children}
        </Button>
    );

    const refused = errors.code ?? errors.action ?? errors.website;

    return (
        <>
            {trigger}
            <Dialog open={open} onOpenChange={change}>
                <DialogContent className="sm:max-w-sm">
                    <form onSubmit={send} className="space-y-5">
                        <DialogHeader className="items-center text-center">
                            <span
                                aria-hidden="true"
                                className="bg-brand-subtle text-brand mb-1 flex size-10 items-center justify-center rounded-full"
                            >
                                <ShieldCheck className="size-5" />
                            </span>
                            <DialogTitle>
                                {t('store_updates.code_title')}
                            </DialogTitle>
                            <DialogDescription>{what}</DialogDescription>
                        </DialogHeader>

                        <div className="flex flex-col items-center gap-2">
                            <InputOTP
                                name="code"
                                aria-label={t('store_updates.code_label')}
                                maxLength={OTP_MAX_LENGTH}
                                value={code}
                                onChange={setCode}
                                disabled={busy}
                                pattern={REGEXP_ONLY_DIGITS}
                                autoFocus
                            >
                                <InputOTPGroup>
                                    {Array.from(
                                        { length: OTP_MAX_LENGTH },
                                        (_, index) => (
                                            <InputOTPSlot
                                                key={index}
                                                index={index}
                                            />
                                        ),
                                    )}
                                </InputOTPGroup>
                            </InputOTP>
                            <InputError
                                message={refused}
                                className="text-center"
                            />
                        </div>

                        <div className="grid gap-2">
                            <SubmitButton
                                processing={busy}
                                disabled={busy || code.length < OTP_MAX_LENGTH}
                                className="w-full"
                            >
                                {words}
                            </SubmitButton>
                            <Button
                                type="button"
                                variant="ghost"
                                className="w-full"
                                onClick={() => change(false)}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
