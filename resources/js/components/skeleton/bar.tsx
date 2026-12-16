import { Fragment } from 'react';

/**
 * The place of a few words, or a figure, that are still on their way: a bar as
 * wide as they are likely to be, in the size and on the line of the text it
 * stands in. `words` are widths in the size of that text's letters; `label` is
 * what is read out in its place, where nothing else says that it is loading.
 */
export default function Bar({
    words,
    label,
    className,
}: {
    words: number[];
    label?: string;
    className?: string;
}) {
    return (
        <>
            {label && <span className="sr-only">{label}</span>}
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
        </>
    );
}
