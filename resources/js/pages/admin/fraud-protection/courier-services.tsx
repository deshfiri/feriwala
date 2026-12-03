import { Form, Link } from '@inertiajs/react';
import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { index as steadfastSettings } from '@/routes/admin/courier/steadfast';
import { test, update } from '@/routes/admin/fraud-protection/couriers';
import type { CourierService } from './types';

/**
 * The services asked about a customer's parcels. A saved detail is never shown
 * again: an empty box keeps it.
 */
export default function CourierServices({
    services,
    canEdit,
}: {
    services: CourierService[];
    canEdit: boolean;
}) {
    return (
        <div className="space-y-6">
            {services.map((service) => (
                <ServiceCard
                    key={service.code}
                    service={service}
                    canEdit={canEdit}
                />
            ))}
        </div>
    );
}

function ServiceCard({
    service,
    canEdit,
}: {
    service: CourierService;
    canEdit: boolean;
}) {
    const { t } = useTranslation();
    const state = !service.configured
        ? 'needs_details'
        : service.enabled
          ? 'on'
          : 'off';

    return (
        <EditCard
            canEdit={canEdit}
            title={t(`fraud.courier.services.${service.code}`)}
            description={t(`fraud.courier.hints.${service.code}`)}
            badge={
                <StatusPill
                    tone={
                        state === 'on'
                            ? 'success'
                            : state === 'off'
                              ? 'neutral'
                              : 'warning'
                    }
                    label={t(`fraud.courier.${state}`)}
                />
            }
            after={
                <div className="space-y-3">
                    {service.code === 'steadfast' && (
                        <Link
                            href={steadfastSettings()}
                            className="text-primary text-sm underline-offset-4 hover:underline"
                        >
                            {t('fraud.courier.steadfast_link')}
                        </Link>
                    )}
                    {canEdit && service.configured && (
                        <Form
                            {...test.form(service.code)}
                            options={{ preserveScroll: true }}
                        >
                            {({ errors, processing }) => (
                                <div className="flex flex-wrap items-end gap-2">
                                    <FormField
                                        label={t('fraud.courier.test_mobile')}
                                        error={errors.mobile}
                                        className="w-64"
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="mobile"
                                                inputMode="tel"
                                                placeholder="01XXXXXXXXX"
                                                required
                                            />
                                        )}
                                    </FormField>
                                    <SubmitButton
                                        variant="outline"
                                        processing={processing}
                                    >
                                        {t('fraud.courier.test')}
                                    </SubmitButton>
                                </div>
                            )}
                        </Form>
                    )}
                </div>
            }
        >
            <EditForm
                {...update.form(service.code)}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        {service.fields.length > 0 && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                {service.fields.map((item) => (
                                    <FormField
                                        key={item.name}
                                        label={t(
                                            `fraud.courier.fields.${item.name}`,
                                        )}
                                        error={errors[item.name]}
                                        hint={
                                            item.saved
                                                ? t('fraud.courier.saved_value')
                                                : undefined
                                        }
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name={item.name}
                                                type={
                                                    item.name === 'username' ||
                                                    item.name === 'client_id'
                                                        ? 'text'
                                                        : 'password'
                                                }
                                                autoComplete="off"
                                                data-1p-ignore
                                            />
                                        )}
                                    </FormField>
                                ))}
                            </div>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <input type="hidden" name="enabled" value="0" />
                            <input
                                type="checkbox"
                                name="enabled"
                                value="1"
                                defaultChecked={service.enabled}
                            />
                            {t('fraud.courier.enabled')}
                        </label>
                        <InputError message={errors.enabled} />
                        <SubmitButton size="sm" processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
