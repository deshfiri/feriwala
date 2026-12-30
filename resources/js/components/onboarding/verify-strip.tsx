import type { ReactNode } from 'react';
import { ArrowRight } from '@/components/icons';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type ToVerify = {
    /** What is new, as in "This is a new number". */
    words: string;
    processing: boolean;
    onVerify: () => void;
};

/**
 * A field, and under it the strip that offers to verify what was typed (the
 * owner's pick, D150): the two read as one box, outlined together while the
 * field is in use. With nothing to verify it is the field alone. The wrapper
 * stays either way, so the field keeps the cursor when the strip comes. The
 * strip is thin (the owner); the press reaches a little below it, for a thumb.
 */
export default function VerifyStrip({
    verify,
    children,
}: {
    verify?: ToVerify | null;
    /** The field, given the classes that join it to the strip. */
    children: (className: string | undefined) => ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <div
            className={cn(
                'group/verify rounded-lg',
                verify &&
                    'focus-within:ring-ring/50 transition-shadow focus-within:ring-[3px]',
            )}
        >
            {/* `!`: app.css gives every input its own corners and outline. */}
            {children(
                verify
                    ? 'border-b-brand-border! rounded-b-none! shadow-none focus-within:ring-0! focus-visible:ring-0! [&>*]:rounded-b-none'
                    : undefined,
            )}
            {verify && (
                <button
                    type="button"
                    onClick={verify.onVerify}
                    disabled={verify.processing}
                    className="border-input bg-brand-subtle group-focus-within/verify:border-ring relative flex min-h-7 w-full items-center justify-between gap-3 rounded-b-lg border border-t-0 px-3 text-start text-xs outline-none after:absolute after:inset-x-0 after:top-0 after:-bottom-3 disabled:cursor-wait"
                >
                    <span>{verify.words}</span>
                    <span className="text-brand-strong flex shrink-0 items-center gap-1 font-semibold">
                        {t('onboarding.contact.verify')}
                        {verify.processing ? (
                            <Spinner className="size-3.5" />
                        ) : (
                            <ArrowRight
                                aria-hidden="true"
                                className="size-3.5"
                            />
                        )}
                    </span>
                </button>
            )}
        </div>
    );
}
