import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { useSupportPaths } from '@/lib/support-paths';
import { index } from '@/routes/support';
import type { SupportOption } from '@/types/support';

type Category = SupportOption & { related_kinds: string[] };

type Props = {
    categories: Category[];
    websites: SupportOption[];
    related: Record<string, SupportOption[]>;
    limits: {
        max_files: number;
        max_mb: number;
        max_video_mb: number;
        accept: string;
    };
};

/**
 * Opening a ticket. Only what Banij does not already know is asked: the
 * business and the person come from the session. The record a ticket is
 * about is picked from the partner's own, and checked again on the server.
 */
export default function SupportCreate({
    categories,
    websites,
    related,
    limits,
}: Props) {
    const { t } = useTranslation();
    const paths = useSupportPaths();
    const [categoryId, setCategoryId] = useState('');
    const [kind, setKind] = useState('');

    const category = categories.find((item) => item.value === categoryId);
    const kinds = category?.related_kinds ?? [];
    const choices = kind !== '' ? (related[kind] ?? []) : [];

    return (
        <>
            <Head title={t('support.new_ticket')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('support.new_ticket')}
                    back={{ href: paths.index(), label: t('support.back') }}
                />

                <Notice tone="info" inset>
                    {t('support.no_secrets')}
                </Notice>

                <SectionCard>
                    <Form {...paths.store()} className="grid gap-5">
                        {({ errors, processing }) => (
                            <>
                                <FormField
                                    label={t('support.fields.category')}
                                    error={errors.category}
                                    required
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            name="category"
                                            value={categoryId}
                                            onChange={(event) => {
                                                setCategoryId(
                                                    event.target.value,
                                                );
                                                setKind('');
                                            }}
                                            required
                                        >
                                            <option value="">
                                                {t('support.choose_category')}
                                            </option>
                                            {categories.map((item) => (
                                                <option
                                                    key={item.value}
                                                    value={item.value}
                                                >
                                                    {item.label}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                    )}
                                </FormField>

                                <FormField
                                    label={t('support.fields.subject')}
                                    error={errors.subject}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="subject"
                                            maxLength={200}
                                            minLength={5}
                                            required
                                            autoComplete="off"
                                            placeholder={t(
                                                'placeholder.subject',
                                            )}
                                        />
                                    )}
                                </FormField>

                                <FormField
                                    label={t('support.fields.description')}
                                    info={t('support.fields.description_help')}
                                    error={errors.description}
                                    required
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            name="description"
                                            rows={6}
                                            minLength={10}
                                            maxLength={10000}
                                            required
                                            placeholder={t(
                                                'placeholder.happened',
                                            )}
                                        />
                                    )}
                                </FormField>

                                {websites.length > 1 && (
                                    <FormField
                                        label={t('support.fields.website')}
                                        error={errors.website}
                                    >
                                        {(field) => (
                                            <NativeSelect
                                                {...field}
                                                name="website"
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    {t(
                                                        'support.not_about_website',
                                                    )}
                                                </option>
                                                {websites.map((website) => (
                                                    <option
                                                        key={website.value}
                                                        value={website.value}
                                                    >
                                                        {website.label}
                                                    </option>
                                                ))}
                                            </NativeSelect>
                                        )}
                                    </FormField>
                                )}
                                {websites.length === 1 && (
                                    <input
                                        type="hidden"
                                        name="website"
                                        value={websites[0].value}
                                    />
                                )}

                                {kinds.length > 0 && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label={t(
                                                'support.fields.related_kind',
                                            )}
                                            error={errors.related_kind}
                                        >
                                            {(field) => (
                                                <NativeSelect
                                                    {...field}
                                                    name="related_kind"
                                                    value={kind}
                                                    onChange={(event) =>
                                                        setKind(
                                                            event.target.value,
                                                        )
                                                    }
                                                >
                                                    <option value="">
                                                        {t(
                                                            'support.related.none',
                                                        )}
                                                    </option>
                                                    {kinds.map((item) => (
                                                        <option
                                                            key={item}
                                                            value={item}
                                                        >
                                                            {t(
                                                                `support.related.${item}`,
                                                            )}
                                                        </option>
                                                    ))}
                                                </NativeSelect>
                                            )}
                                        </FormField>

                                        {kind !== '' && (
                                            <FormField
                                                label={t(
                                                    `support.related.${kind}`,
                                                )}
                                                description={
                                                    kind === 'product'
                                                        ? t(
                                                              'support.related.product_help',
                                                          )
                                                        : undefined
                                                }
                                                error={errors.related_id}
                                                required
                                            >
                                                {(field) =>
                                                    kind === 'product' ? (
                                                        <Input
                                                            {...field}
                                                            name="related_id"
                                                            maxLength={80}
                                                            required
                                                            autoComplete="off"
                                                            placeholder={t(
                                                                'placeholder.example',
                                                                {
                                                                    value: 'A1B2C3D4E',
                                                                },
                                                            )}
                                                        />
                                                    ) : (
                                                        <NativeSelect
                                                            {...field}
                                                            name="related_id"
                                                            defaultValue=""
                                                            required
                                                        >
                                                            <option value="">
                                                                {t(
                                                                    'support.related.choose',
                                                                )}
                                                            </option>
                                                            {choices.map(
                                                                (choice) => (
                                                                    <option
                                                                        key={
                                                                            choice.value
                                                                        }
                                                                        value={
                                                                            choice.value
                                                                        }
                                                                    >
                                                                        {
                                                                            choice.label
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </NativeSelect>
                                                    )
                                                }
                                            </FormField>
                                        )}
                                    </div>
                                )}

                                <FormField
                                    label={t('support.fields.attachments')}
                                    description={t(
                                        'support.fields.attachments_help',
                                        {
                                            count: limits.max_files,
                                            size: limits.max_mb,
                                            video: limits.max_video_mb,
                                        },
                                    )}
                                    error={
                                        errors.attachments ??
                                        errors['attachments.0']
                                    }
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            type="file"
                                            name="attachments[]"
                                            multiple
                                            accept={limits.accept}
                                        />
                                    )}
                                </FormField>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="w-full sm:w-fit"
                                >
                                    {processing && <Spinner />}
                                    {t('support.submit_ticket')}
                                </Button>
                            </>
                        )}
                    </Form>
                </SectionCard>
            </PageContainer>
        </>
    );
}

SupportCreate.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
