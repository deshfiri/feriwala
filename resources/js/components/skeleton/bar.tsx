import { Fragment } from 'react';

/**
 * The place of a few words, or a figure, that are still on their way: a bar as
 * wide as they are likely to be, in the size and on the line of the text it
 * stands in. `words` are widths in the size of that text's letters.
 */
export default function Bar({
    words,
    className,
}: {
    words: number[];
    className?: string;
}) {
    return (
        <span data-skeleton="" aria-hidden="true" className={className}>
            <i className="sk-t">
                {words.map((width, index) => (
                    <Fragment key={index}>
                        {index > 0 && ' '}
                        <u style={{ width: `${width}em` }} />
                    </Fragment>
                ))}
            </i>
        </span>
    );
}
