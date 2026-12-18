import { useRef, type ElementType, type ReactNode } from 'react';
import {
    SectionSkeleton,
    useRememberSection,
    type Shape,
} from '@/components/skeleton/section-skeleton';
import { useSectionArrival } from '@/hooks/use-page-arrival';
import { useTranslation } from '@/hooks/use-translation';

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
    className,
    children,
    ...rest
}: {
    name: string;
    shape: Shape;
    content: unknown;
    as?: ElementType;
    className?: string;
    children: ReactNode;
    'data-test'?: string;
}) {
    const { t } = useTranslation();
    const section = useRef<HTMLElement>(null);

    useRememberSection(section, name, content);
    useSectionArrival(section, content === null || content === undefined);

    if (content === null || content === undefined) {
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
        <Tag ref={section} className={className} {...rest}>
            {children}
        </Tag>
    );
}
