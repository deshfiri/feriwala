import { cn } from '@/lib/utils';

/**
 * A courier, shown by its own logo, or by its name when there is none (the
 * manual courier) or the image cannot load. The name is always the image's
 * alternative text, so it reads the same to a screen reader.
 */
export default function CourierLogo({
    name,
    logo,
    className,
}: {
    name: string;
    logo?: string | null;
    className?: string;
}) {
    if (!logo) {
        return <span className={cn('truncate', className)}>{name}</span>;
    }

    return (
        <img
            src={logo}
            alt={name}
            title={name}
            className={cn('h-4 w-auto max-w-24 object-contain', className)}
            data-test="courier-logo"
        />
    );
}
