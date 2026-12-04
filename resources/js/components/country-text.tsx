import CountryFlag from '@/components/country-flag';
import { readCountry } from '@/lib/phone';

/** A country's flag and name, from its code or its name. */
export default function CountryText({
    country,
    fallback = '—',
}: {
    country: string | null | undefined;
    fallback?: string;
}) {
    const found = readCountry(country);

    if (!found) {
        return <>{country || fallback}</>;
    }

    return (
        <span className="inline-flex items-center gap-1.5 align-bottom">
            <CountryFlag country={found.code} className="size-4" />
            {found.name}
        </span>
    );
}
