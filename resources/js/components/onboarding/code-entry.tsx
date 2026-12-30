import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useEffect, useRef, useState, type ComponentProps } from 'react';
import FormField from '@/components/forms/form-field';
import SendAgain, { type Sending } from '@/components/onboarding/send-again';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export const CODE_LENGTH = 6;

/**
 * What is typed in the boxes. A code that was refused is cleared once it has
 * been checked, with the cursor back in the first box, ready for another.
 */
export function useCode(checking: boolean) {
    const [code, setCode] = useState('');
    const boxes = useRef<HTMLInputElement>(null);
    const checked = useRef(false);

    useEffect(() => {
        if (checked.current && !checking) {
            setCode('');
            boxes.current?.focus();
        }

        checked.current = checking;
    }, [checking]);

    return { code, setCode, boxes };
}

/**
 * The code we sent, and Send again under it (D113, D150): one field, the same
 * on the Verify step and in the popup for a new mobile. The last digit sends it
 * by itself; the button that verifies it is the caller's.
 */
export default function CodeEntry({
    code,
    setCode,
    boxes,
    length = CODE_LENGTH,
    error,
    checking,
    onComplete,
    ...sending
}: ReturnType<typeof useCode> & {
    length?: number;
    error?: string;
    checking: boolean;
    onComplete: ComponentProps<typeof InputOTP>['onComplete'];
} & Sending) {
    const { t } = useTranslation();

    return (
        <FormField label={t('onboarding.contact.code')} error={error} required>
            {(props) => (
                <div className="grid justify-items-start gap-3">
                    <InputOTP
                        {...props}
                        ref={boxes}
                        maxLength={length}
                        value={code}
                        onChange={setCode}
                        onComplete={onComplete}
                        disabled={checking}
                        pattern={REGEXP_ONLY_DIGITS}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        autoFocus
                        // They share the width there is, each a thumb's size.
                        containerClassName="w-full sm:max-w-100"
                    >
                        <InputOTPGroup className="w-full">
                            {Array.from({ length }, (_, index) => (
                                <InputOTPSlot
                                    key={index}
                                    index={index}
                                    className={cn(
                                        'h-11 w-auto flex-1 text-base font-medium max-sm:h-12 max-sm:text-lg',
                                        error && 'border-danger',
                                    )}
                                />
                            ))}
                        </InputOTPGroup>
                    </InputOTP>
                    <SendAgain {...sending} />
                </div>
            )}
        </FormField>
    );
}
