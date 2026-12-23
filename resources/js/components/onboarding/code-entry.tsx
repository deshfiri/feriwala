import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

const LENGTH = 6;

/**
 * The second half of proving a mobile (D113): the six boxes for the code we
 * sent, Confirm, and Send again. Whatever sent the code and checks it is the
 * caller's; this only collects it.
 */
export default function CodeEntry({
    sentTo,
    error,
    processing,
    onConfirm,
    onResend,
}: {
    sentTo: string;
    error?: string;
    processing: boolean;
    onConfirm: (code: string) => void;
    onResend: () => void;
}) {
    const { t } = useTranslation();
    const [code, setCode] = useState('');

    return (
        <div className="space-y-3">
            <p className="text-sm">
                {t('onboarding.contact.code_sent', { mobile: sentTo })}
            </p>
            <div className="flex flex-wrap items-center gap-3">
                <InputOTP
                    maxLength={LENGTH}
                    value={code}
                    onChange={setCode}
                    disabled={processing}
                    pattern={REGEXP_ONLY_DIGITS}
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    aria-label={t('onboarding.contact.code')}
                    aria-invalid={error ? true : undefined}
                    onComplete={(value: string) => onConfirm(value)}
                >
                    <InputOTPGroup>
                        {Array.from({ length: LENGTH }, (_, index) => (
                            <InputOTPSlot key={index} index={index} />
                        ))}
                    </InputOTPGroup>
                </InputOTP>
                <Button
                    type="button"
                    disabled={code.length !== LENGTH || processing}
                    onClick={() => onConfirm(code)}
                >
                    {processing && <Spinner className="size-3.5" />}
                    {t('onboarding.contact.confirm')}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    disabled={processing}
                    onClick={() => {
                        setCode('');
                        onResend();
                    }}
                >
                    {t('onboarding.contact.send_again')}
                </Button>
            </div>
            <InputError message={error} />
        </div>
    );
}
