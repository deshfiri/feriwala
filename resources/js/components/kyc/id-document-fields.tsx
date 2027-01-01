import { useState } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import type { KycFacts } from '@/components/kyc/submitted-kyc';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';

/** Where an Edit pop-up may fill in KYC answers (D133), from the server. */
export type KycFill = {
    open: boolean;
    fields: string[];
    /** The identity documents the round asks for: National ID, Passport, Driving Licence. */
    documents?: { key: string; name: string; number_label: string }[];
    /** The document already given, or the National ID. */
    document?: string | null;
    /**
     * Per field (D134): into their KYC, kept as typed in by staff (their KYC
     * never asked for it, or it is closed), or held by the KYC as it is.
     */
    modes?: Record<string, 'kyc' | 'manual' | 'locked'>;
};

/**
 * Whether a KYC field may be typed in, and what its box shows: what is on
 * record now, or that the KYC already holds it (D134). Only a value the KYC
 * holds, which neither it nor staff may change (D164), is locked. With nothing on record it says
 * `empty`, what to type.
 */
export function kycInput(
    kyc: KycFill,
    key: string,
    now: string | null | undefined,
    given: string,
    empty: string,
): { disabled: boolean; placeholder: string } {
    const locked = (kyc.modes?.[key] ?? 'manual') === 'locked';

    return {
        disabled: locked,
        placeholder: now ?? (locked ? given : empty),
    };
}

/**
 * Which identity document, and its number (Project Owner, 2026-12-26: "make
 * sure which ID: National ID, Passport or Driving License"): the number is
 * saved into their KYC under the document chosen while it is open, and kept
 * as typed in by staff otherwise (D134), read back under its name. What it
 * holds now shows in the box.
 */
export default function IdDocumentFields({
    kyc,
    facts,
    errors,
}: {
    kyc: KycFill;
    facts?: KycFacts | null;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTranslation();
    const documents = kyc.documents ?? [];
    const [chosen, setChosen] = useState(
        kyc.document ?? documents[0]?.key ?? '',
    );
    const document = documents.find((each) => each.key === chosen);
    // What is on record now, only under the document it was given for.
    const now =
        facts?.id_number && facts.id_document === document?.name
            ? facts.id_number.preview
            : null;
    const input = kycInput(
        kyc,
        'id_number',
        now,
        t('account.profile_edit.kyc.given'),
        t('placeholder.as_on_document'),
    );

    return (
        <>
            <FormField
                label={t('account.profile_edit.kyc.id_document')}
                error={errors['kyc.id_document']}
            >
                {(field) => (
                    <NativeSelect
                        {...field}
                        name="kyc[id_document]"
                        value={chosen}
                        onChange={(event) => setChosen(event.target.value)}
                        disabled={input.disabled}
                    >
                        {documents.map((each) => (
                            <option key={each.key} value={each.key}>
                                {each.name}
                            </option>
                        ))}
                    </NativeSelect>
                )}
            </FormField>
            <FormField
                label={
                    document?.number_label ??
                    t('account.profile_edit.facts.id_number')
                }
                error={errors['kyc.id_number']}
            >
                {(field) => (
                    <Input
                        {...field}
                        name="kyc[id_number]"
                        placeholder={input.placeholder}
                        disabled={input.disabled}
                        autoComplete="off"
                    />
                )}
            </FormField>
        </>
    );
}
