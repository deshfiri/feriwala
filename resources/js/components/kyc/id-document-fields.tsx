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
};

/**
 * Which identity document, and its number (Project Owner, 2026-12-26: "make
 * sure which ID: National ID, Passport or Driving License"): the number is
 * saved into their KYC under the document chosen, and read back under its
 * name. Why it cannot be filled in, or what it holds now, shows in the box.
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
    const asked = documents.length > 0;
    const reason = !asked
        ? t('account.profile_edit.kyc.not_asked')
        : !kyc.open
          ? t('account.profile_edit.kyc.locked')
          : null;
    // What the round holds now, only under the document it was given for.
    const now =
        facts?.id_number && facts.id_document === document?.name
            ? facts.id_number.preview
            : null;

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
                        disabled={reason !== null}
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
                        placeholder={reason ?? now ?? ''}
                        disabled={reason !== null}
                        autoComplete="off"
                    />
                )}
            </FormField>
        </>
    );
}
