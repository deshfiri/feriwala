import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { toast } from 'sonner';
import type { LucideIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useConfirm } from '@/hooks/use-confirm';
import { cn } from '@/lib/utils';

/** A refusal said out loud: a button that seems to do nothing is worse. */
export const sayRefusal = (errors: Record<string, string>) => {
    const message = Object.values(errors)[0];

    if (message) {
        toast.error(message);
    }
};

/**
 * A button for something that changes live stores: says what will happen before
 * it does. The server wants the password or passkey confirmed lately too, and
 * asks for it by itself (lib/confirm-in-place.ts).
 *
 * With `icon`, it is a round icon button with its words in a tooltip, for a
 * table row where a line of words would crowd the store's own.
 */
export default function LiveButton({
    url,
    body = {},
    what,
    onDone,
    icon: Icon,
    label,
    children,
    className,
    disabled,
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
    const confirm = useConfirm();
    const [busy, setBusy] = useState(false);

    const send = async () => {
        const yes = await confirm({
            description: what,
            confirmLabel: label ?? children,
            destructive: false,
        });

        if (!yes) {
            return;
        }

        router.post(url, body, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: () => onDone?.(),
            onError: sayRefusal,
        });
    };

    const shared = {
        ...button,
        type: 'button' as const,
        disabled: disabled || busy,
        'aria-busy': busy || undefined,
        onClick: () => void send(),
    };

    if (!Icon) {
        return (
            <Button {...shared} className={className}>
                {busy && <Spinner />}
                {children}
            </Button>
        );
    }

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    {...shared}
                    size="icon"
                    variant={button.variant ?? 'outline'}
                    aria-label={label}
                    className={cn('size-8 rounded-full', className)}
                >
                    {busy ? (
                        <Spinner />
                    ) : (
                        <Icon aria-hidden="true" className="size-4" />
                    )}
                </Button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
