import { useState } from 'react';
import { Wallet } from '@/components/icons';

/**
 * Gateway name → logo file in `public/images`. A gateway with no entry, or whose
 * file is missing, shows its text label instead.
 */
const GATEWAY_LOGOS: Record<string, string> = {
    eps: '/images/eps_logo.png',
    sslcommerz: '/images/sslcommerz_logo.png',
};

/**
 * A gateway's name, or its own logo where one is available.
 *
 * The label stays as the image's alt text, so a screen reader and the radio's own
 * label still say which gateway this is.
 */
export default function GatewayName({
    name,
    label,
    className = 'h-7',
}: {
    name: string;
    label: string;
    className?: string;
}) {
    const [failed, setFailed] = useState(false);
    const logo = GATEWAY_LOGOS[name];

    // The wallet is Banij's own, so it carries Banij's wallet mark, not a logo file.
    if (name === 'wallet') {
        return (
            <span className="inline-flex items-center gap-2 font-medium">
                <span
                    aria-hidden="true"
                    className="bg-brand-subtle text-brand ring-brand/20 flex size-7 items-center justify-center rounded-md ring-1"
                    data-test="wallet-icon"
                >
                    <Wallet className="size-4" />
                </span>
                {label}
            </span>
        );
    }

    if (!logo || failed) {
        return <span className="font-medium uppercase">{label}</span>;
    }

    return (
        <img
            src={logo}
            alt={label}
            onError={() => setFailed(true)}
            className={`${className} w-auto object-contain`}
        />
    );
}
