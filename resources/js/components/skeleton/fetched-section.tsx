import { useRef, type ElementType, type ReactNode } from 'react';
import {
    SectionSkeleton,
    useRememberSection,
    type Shape,
} from '@/components/skeleton/section-skeleton';
import { useHandover } from '@/hooks/use-handover';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * What a window, a side panel or a card fetches for itself after it opens,
 * standing in its own skeleton until it has it.
 *
 * `content` is what was fetched, or null while it is on its way. `as` is for
 * where only certain elements may stand, as in a list or a table.
 */
export default function FetchedSection({
    name,
    shape,
    content,
    as: Tag = 'div',
    remember = true,
    className,
    children,
    ...rest
}: {
    name: string;
    shape: Shape;
    content: unknown;
    as?: ElementType;
    /** False for a look not to wait in next time: a list with nothing in it. */
    remember?: boolean;
    className?: string;
    children: ReactNode;
    id?: string;
    role?: string;
    'data-test'?: string;
}) {
    const { t } = useTranslation();
    const section = useRef<HTMLElement>(null);

    const waiting = content === null || content === undefined;
    // In a list or a table only its own rows may stand: they change at once.
    const leaving = useHandover(waiting) && Tag === 'div';

    useRememberSection(section, name, remember ? content : null, shape);

    if (waiting) {
        return (
            <>
                {Tag !== 'tbody' && (
                    <p role="status" className="sr-only">
                        {t('common.table.loading')}
                    </p>
                )}
                <SectionSkeleton
                    as={Tag}
                    name={name}
                    shape={shape}
                    className={className}
                />
            </>
        );
    }

    return (
        <Tag
            ref={section}
            className={className}
            data-handover={leaving ? '' : undefined}
            {...rest}
        >
            {leaving && (
                <SectionSkeleton
                    name={name}
                    shape={shape}
                    className={cn(className, 'skeleton-leaving')}
                />
            )}
            {children}
        </Tag>
    );
}
