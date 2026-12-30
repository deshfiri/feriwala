import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/** How long the server waits before it sends another to the same place. */
export const WAIT_SECONDS = 60;

export type Sending = {
    /** When the last one went out, in milliseconds. */
    sentAt: number;
    sending: boolean;
    onSendAgain: () => void;
};

/** Send again, counting down while the server would still refuse it. */
export default function SendAgain({ sentAt, sending, onSendAgain }: Sending) {
    const { t } = useTranslation();
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        setNow(Date.now());
        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [sentAt]);

    const left = Math.min(
        WAIT_SECONDS,
        Math.ceil((sentAt - now) / 1000) + WAIT_SECONDS,
    );

    return (
        <Button
            type="button"
            variant="link"
            // Grey while it only counts down, a link once it can be pressed.
            className="disabled:text-muted-foreground h-auto px-0 py-0.5 tabular-nums disabled:font-normal disabled:opacity-100"
            disabled={sending || left > 0}
            onClick={onSendAgain}
        >
            {sending && <Spinner className="size-3.5" />}
            {left > 0
                ? t('onboarding.contact.send_again_in', { seconds: left })
                : t('onboarding.contact.send_again')}
        </Button>
    );
}
