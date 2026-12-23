import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';

/** One field Banij asked the partner to fix, with its note (D117). */
export type CorrectionField = {
    key: string;
    section: 'personal' | 'business' | 'domain';
    label: string;
    note: string | null;
};

/**
 * What Banij asked the partner to fix (D117): each field by name with its
 * note, then Banij's message. The same on the status page, the details and
 * business forms and the review, so the partner reads it one way everywhere.
 */
export default function CorrectionNotice({
    fields = [],
    feedback,
    title,
}: {
    fields?: CorrectionField[];
    feedback: string | null;
    title?: string;
}) {
    const { t } = useTranslation();

    return (
        <Notice
            tone="warning"
            title={title ?? t('onboarding.review.correction')}
        >
            {fields.length > 0 && (
                <>
                    <p>{t('onboarding.correction.fix_these')}</p>
                    <ul className="my-2 list-disc space-y-0.5 pl-5">
                        {fields.map((field) => (
                            <li key={field.key}>
                                <span className="font-medium">
                                    {field.label}
                                </span>
                                {field.note && `: ${field.note}`}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {feedback && <p className="whitespace-pre-line">{feedback}</p>}
        </Notice>
    );
}

/** The note for a field Banij asked to be fixed: '' with no note, undefined when not asked. */
export function askedFor(
    fields: CorrectionField[] | undefined,
    key: string,
): string | undefined {
    const field = fields?.find((candidate) => candidate.key === key);

    return field === undefined ? undefined : (field.note ?? '');
}
