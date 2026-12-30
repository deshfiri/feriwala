import type { ComponentProps } from 'react';
import CodeBoxes from '@/components/forms/code-boxes';
import FormField from '@/components/forms/form-field';

/**
 * The code on a page of its own. The page's title and the line under it say
 * what to type, so the field's name is there for screen readers only.
 */
export default function CodeField({
    label,
    error,
    ...boxes
}: { label: string; error?: string } & ComponentProps<typeof CodeBoxes>) {
    return (
        <FormField
            label={label}
            error={error}
            required
            className="gap-0 [&_label]:sr-only"
        >
            {(props) => <CodeBoxes {...props} {...boxes} />}
        </FormField>
    );
}
