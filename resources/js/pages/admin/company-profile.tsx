import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import CompanyProfileController from '@/actions/App/Http/Controllers/Admin/CompanyProfileController';
import SubmitButton from '@/components/forms/submit-button';
import Textarea from '@/components/forms/textarea';
import InfoTip from '@/components/info-tip';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Field =
    | 'legal_name'
    | 'trading_name'
    | 'address'
    | 'phone'
    | 'email'
    | 'website'
    | 'bin'
    | 'tin'
    | 'trade_licence'
    | 'document_note';

type Props = {
    /** What has been saved; null where nothing has. */
    company: Record<Field, string | null>;
    /** What a blank name falls back to on documents (the app's name). */
    fallback: { name: string };
    /** The longest value each field accepts. */
    limits: Record<Field, number>;
};

type Group = {
    key: string;
    fields: {
        name: Field;
        type?: 'text' | 'email' | 'tel' | 'url';
        multiline?: boolean;
        required?: boolean;
        placeholder: string;
    }[];
};

/**
 * Banij's company details: the legal entity every invoice and receipt is
 * issued under ("Winter Technologies Limited, trading as Banij"), the office's
 * contact lines and the registration numbers business customers need.
 */
export default function CompanyProfile({ company, fallback, limits }: Props) {
    const { t } = useTranslation();

    const groups: Group[] = [
        {
            key: 'identity',
            fields: [
                {
                    name: 'legal_name',
                    required: true,
                    placeholder: t('settings.company.legal_name_placeholder'),
                },
                {
                    name: 'trading_name',
                    required: true,
                    placeholder: t('settings.company.trading_name_placeholder'),
                },
            ],
        },
        {
            key: 'contact',
            fields: [
                {
                    name: 'address',
                    multiline: true,
                    placeholder: t('address.banij.detailed_placeholder'),
                },
                { name: 'phone', type: 'tel', placeholder: '01XXXXXXXXX' },
                {
                    name: 'email',
                    type: 'email',
                    placeholder: 'email@example.com',
                },
                { name: 'website', type: 'url', placeholder: 'https://' },
            ],
        },
        {
            key: 'registration',
            fields: [
                { name: 'bin', placeholder: t('placeholder.as_on_document') },
                { name: 'tin', placeholder: t('placeholder.as_on_document') },
                {
                    name: 'trade_licence',
                    placeholder: t('placeholder.as_on_document'),
                },
            ],
        },
        {
            key: 'document',
            fields: [
                {
                    name: 'document_note',
                    multiline: true,
                    placeholder: t('placeholder.document_note'),
                },
            ],
        },
    ];

    const shown = (field: Field) =>
        company[field] ??
        (field === 'legal_name' || field === 'trading_name'
            ? fallback.name
            : null);

    return (
        <>
            <Head title={t('settings.company.title')} />

            <PageContainer width="narrow">
                <PageHeader title={t('settings.company.title')} />

                <EditCard
                    title={t('settings.company.title')}
                    summary={groups.flatMap((group) =>
                        group.fields.map((field) => ({
                            label: t(`settings.company.${field.name}`),
                            value: shown(field.name),
                            wide: field.multiline,
                        })),
                    )}
                >
                    <EditForm
                        {...CompanyProfileController.update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-8"
                    >
                        {({ errors, processing }) => (
                            <>
                                {groups.map((group) => (
                                    <fieldset
                                        key={group.key}
                                        className="space-y-4"
                                    >
                                        <legend className="mb-3">
                                            <span className="flex items-center gap-1.5 text-sm font-semibold">
                                                {t(
                                                    `settings.company.${group.key}`,
                                                )}
                                                <InfoTip
                                                    text={t(
                                                        `settings.company.${group.key}_help`,
                                                    )}
                                                />
                                            </span>
                                        </legend>

                                        <div className="grid gap-4 sm:grid-cols-2">
                                            {group.fields.map((field) => {
                                                const id = `company-${field.name}`;
                                                const error =
                                                    errors[field.name];

                                                return (
                                                    <div
                                                        key={field.name}
                                                        className={
                                                            field.multiline
                                                                ? 'grid gap-2 sm:col-span-2'
                                                                : 'grid gap-2'
                                                        }
                                                    >
                                                        <Label htmlFor={id}>
                                                            {t(
                                                                `settings.company.${field.name}`,
                                                            )}
                                                        </Label>
                                                        {field.multiline ? (
                                                            <Textarea
                                                                id={id}
                                                                placeholder={
                                                                    field.placeholder
                                                                }
                                                                name={
                                                                    field.name
                                                                }
                                                                rows={3}
                                                                maxLength={
                                                                    limits[
                                                                        field
                                                                            .name
                                                                    ]
                                                                }
                                                                defaultValue={
                                                                    company[
                                                                        field
                                                                            .name
                                                                    ] ?? ''
                                                                }
                                                                aria-invalid={
                                                                    error
                                                                        ? true
                                                                        : undefined
                                                                }
                                                            />
                                                        ) : (
                                                            <Input
                                                                id={id}
                                                                name={
                                                                    field.name
                                                                }
                                                                type={
                                                                    field.type ??
                                                                    'text'
                                                                }
                                                                required={
                                                                    field.required
                                                                }
                                                                maxLength={
                                                                    limits[
                                                                        field
                                                                            .name
                                                                    ]
                                                                }
                                                                placeholder={
                                                                    field.placeholder
                                                                }
                                                                defaultValue={
                                                                    company[
                                                                        field
                                                                            .name
                                                                    ] ?? ''
                                                                }
                                                                aria-invalid={
                                                                    error
                                                                        ? true
                                                                        : undefined
                                                                }
                                                            />
                                                        )}
                                                        <InputError
                                                            message={error}
                                                        />
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </fieldset>
                                ))}

                                <SubmitButton processing={processing}>
                                    {t('common.actions.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </PageContainer>
        </>
    );
}
