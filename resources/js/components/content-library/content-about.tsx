import { RICH_TEXT } from '@/components/forms/rich-text-editor';
import { cn } from '@/lib/utils';

/**
 * The title and description staff gave an item, laid out as they wrote it. The
 * HTML is what the server cleaned, or what the editor on this page has just made.
 */
export default function ContentAbout({
    title,
    html,
    className,
}: {
    title: string | null;
    html: string | null;
    className?: string;
}) {
    if (!title && !html) {
        return null;
    }

    return (
        <div className={cn('space-y-1.5 text-sm break-words', className)}>
            {title && <p className="font-medium">{title}</p>}
            {html && (
                <div
                    className={RICH_TEXT}
                    dangerouslySetInnerHTML={{ __html: html }}
                />
            )}
        </div>
    );
}
