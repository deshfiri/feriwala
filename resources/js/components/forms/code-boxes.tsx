import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useEffect, useRef, type ComponentProps } from 'react';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';

/**
 * A box for each digit of a code, joined into one field in the middle, as high
 * as any other field: the same wherever Banij asks for one, registration and
 * setting up or using the second step of signing in (D153). A code that was
 * refused is cleared once it has been checked, with the cursor back in the
 * first box, ready for another.
 */
export default function CodeBoxes({
    length,
    checking,
    onChange,
    ...props
}: {
    length: number;
    checking: boolean;
    value: string;
    onChange: (value: string) => void;
} & Pick<
    ComponentProps<typeof InputOTP>,
    | 'id'
    | 'name'
    | 'onComplete'
    | 'aria-describedby'
    | 'aria-invalid'
    | 'aria-required'
>) {
    const input = useRef<HTMLInputElement>(null);
    const checked = useRef(false);

    useEffect(() => {
        if (checked.current && !checking) {
            onChange('');
            input.current?.focus();
        }

        checked.current = checking;
        // Only the end of a check clears them.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [checking]);

    return (
        <InputOTP
            {...props}
            ref={input}
            onChange={onChange}
            disabled={checking}
            maxLength={length}
            pattern={REGEXP_ONLY_DIGITS}
            inputMode="numeric"
            autoComplete="one-time-code"
            autoFocus
            containerClassName="justify-center"
        >
            <InputOTPGroup>
                {Array.from({ length }, (_, index) => (
                    <InputOTPSlot
                        key={index}
                        index={index}
                        className={
                            props['aria-invalid'] ? 'border-danger' : undefined
                        }
                    />
                ))}
            </InputOTPGroup>
        </InputOTP>
    );
}
