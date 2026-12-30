import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import type { WebsiteDetail } from '@/types/website';

/**
 * The website's own domain and maintenance note, for the staff who run the platform.
 *
 * Set once when the website was stood up and, until this, impossible to correct:
 * a misspelt domain, a maintenance note left behind. No dates: a website's term
 * and grace period are not typed by staff (owner, 2026-12-19, D88).
 * The domain is the one address a person types. The platform's own generated
 * subdomain label, and the address the partner first asked for, are internal —
 * the storefront keys on the first and staff read the second on the domain card
 * — so neither is a field here. The server holds the domain to the same rules as
 * ever (a real name, held by no other website) and shows what it refuses beside
 * the field. Fees and charges are not here: they are financial records.
 */
export default function WebsiteDetailsForm({
    website,
}: {
    website: WebsiteDetail;
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            summary={[
                { label: t('website.edit.domain'), value: website.domain },
                {
                    label: t('website.edit.maintenance_message'),
                    value: website.lifecycle.maintenance_message,
                },
            ]}
            title={t('website.edit.details_title')}
        >
            <EditForm
                {...WebsiteController.updateDetails.form(website.id)}
                options={{ preserveScroll: true }}
                className="grid gap-4 sm:grid-cols-2"
            >
                {({ processing, errors }) => (
                    <>
                        <FormField
                            label={t('website.edit.domain')}
                            error={errors.domain}
                            hint={t('website.edit.domain_hint')}
                            className="sm:col-span-2"
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="domain"
                                    defaultValue={website.domain ?? ''}
                                    maxLength={253}
                                    placeholder="myshop.com"
                                />
                            )}
                        </FormField>

                        <FormField
                            label={t('website.edit.maintenance_message')}
                            error={errors.maintenance_message}
                            className="sm:col-span-2"
                        >
                            {(field) => (
                                <Textarea
                                    {...field}
                                    name="maintenance_message"
                                    defaultValue={
                                        website.lifecycle.maintenance_message ??
                                        ''
                                    }
                                    maxLength={500}
                                    rows={3}
                                    placeholder={t('placeholder.shop_message')}
                                />
                            )}
                        </FormField>

                        <div className="sm:col-span-2">
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                {t('website.edit.save_details')}
                            </Button>
                        </div>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
