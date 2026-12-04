import { cn } from '@/lib/utils';

/** A country's flag. Pictures, as Windows draws no flag emoji. */
export default function CountryFlag({
    country,
    className,
}: {
    country: string;
    className?: string;
}) {
    return (
        <img
            src={`/flags/${country.toLowerCase()}.svg`}
            alt=""
            loading="lazy"
            width={20}
            height={20}
            className={cn('size-5 shrink-0 rounded-full', className)}
        />
    );
}
