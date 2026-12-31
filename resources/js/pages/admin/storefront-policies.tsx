import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import StorefrontPoliciesController from '@/actions/App/Http/Controllers/Admin/StorefrontPoliciesController';
import SubmitButton from '@/components/forms/submit-button';
import RichTextEditor from '@/components/forms/rich-text-editor';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Texts = Record<string, string | null>;

type Props = {
    /** Each page in each language; null where none is set. */
    policies: Record<string, Texts>;
    pages: string[];
    locales: string[];
    max_length: number;
};

/**
 * The policy pages every storefront shows — one wording for all websites.
 *
 * Saving tells every storefront, so each shows the new text at once. `:shop`
 * and `:contact` are filled in by each storefront with its own details.
 */
export default function StorefrontPolicies({
    policies,
    pages,
    locales,
    max_length: maxLength,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('website.storefront_policies.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('website.storefront_policies.title')}
                    info={t('website.storefront_policies.subtitle')}
                />

                <p className="text-muted-foreground text-sm">
                    {t('website.storefront_policies.hint')}
                </p>

                {pages.map((page) => (
                    <EditCard
                        key={page}
                        title={t(`website.storefront_policies.${page}`)}
                        summary={locales.map((locale) => ({
                            label: t(
                                `website.storefront_policies.locales.${locale}`,
                            ),
                            value: policies[page]?.[locale]
                                ? t('common.saved.set')
                                : null,
                        }))}
                    >
                        <EditForm
                            {...StorefrontPoliciesController.update.form()}
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    {/* All pages are saved together: the ones
                                        not being edited go back unchanged. */}
                                    {pages
                                        .filter((other) => other !== page)
                                        .flatMap((other) =>
                                            locales.map((locale) => (
                                                <input
                                                    key={`${other}-${locale}`}
                                                    type="hidden"
                                                    name={`${other}[${locale}]`}
                                                    value={
                                                        policies[other]?.[
                                                            locale
                                                        ] ?? ''
                                                    }
                                                />
                                            )),
                                        )}

                                    {locales.map((locale) => {
                                        const id = `policy-${page}-${locale}`;
                                        const field = `${page}.${locale}`;

                                        return (
                                            <div
                                                key={locale}
                                                className="grid gap-2"
                                            >
                                                <Label
                                                    id={`${id}-label`}
                                                    htmlFor={id}
                                                >
                                                    {t(
                                                        `website.storefront_policies.locales.${locale}`,
                                                    )}
                                                </Label>
                                                <RichTextEditor
                                                    id={id}
                                                    name={`${page}[${locale}]`}
                                                    maxLength={maxLength}
                                                    lang={locale}
                                                    aria-labelledby={`${id}-label`}
                                                    defaultValue={
                                                        policies[page]?.[
                                                            locale
                                                        ] ?? ''
                                                    }
                                                    invalid={Boolean(
                                                        errors[field],
                                                    )}
                                                    placeholder={t(
                                                        'placeholder.policy',
                                                    )}
                                                />
                                                <InputError
                                                    message={errors[field]}
                                                />
                                            </div>
                                        );
                                    })}

                                    <InputError
                                        message={
                                            Object.entries(errors).find(
                                                ([name]) =>
                                                    !name.startsWith(
                                                        `${page}.`,
                                                    ),
                                            )?.[1]
                                        }
                                    />

                                    <SubmitButton processing={processing}>
                                        {t('common.actions.save')}
                                    </SubmitButton>
                                </>
                            )}
                        </EditForm>
                    </EditCard>
                ))}
            </PageContainer>
        </>
    );
}
