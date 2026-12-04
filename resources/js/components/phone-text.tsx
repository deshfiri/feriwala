import CountryFlag from '@/components/country-flag';
import { readPhone } from '@/lib/phone';

/** A mobile number with its country's flag and code, neatly spaced. */
export default function PhoneText({
    number,
    fallback = '—',
}: {
    number: string | null | undefined;
    fallback?: string;
}) {
    const phone = readPhone(number);

    if (!phone) {
        return <>{number || fallback}</>;
    }

    return (
        <span className="inline-flex items-center gap-1.5 align-bottom whitespace-nowrap tabular-nums">
            <CountryFlag country={phone.country} className="size-4" />
            {phone.shown}
        </span>
    );
}
