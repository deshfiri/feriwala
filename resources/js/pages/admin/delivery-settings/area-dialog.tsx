import { Form } from '@inertiajs/react';
import { useState } from 'react';
import DeliveryZoneController from '@/actions/App/Http/Controllers/Admin/DeliveryZoneController';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SearchSelect from '@/components/forms/search-select';
import SubmitButton from '@/components/forms/submit-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import type { AreaRow } from './area-list';
import type { Zones } from './zones';

/** Adding an area, or changing its name, its district and whether it is on. */
export default function AreaDialog({
    area,
    zones,
    onClose,
    onSaved,
}: {
    area: AreaRow | null;
    zones: Zones;
    onClose: () => void;
    onSaved: () => void;
}) {
    const { t, locale } = useTranslation();
    const [district, setDistrict] = useState(
        area === null ? '' : String(area.district.id),
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            area === null
                                ? 'delivery_zones.areas.add'
                                : 'delivery_zones.areas.edit',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t('delivery_zones.areas.form_help')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...(area === null
                        ? DeliveryZoneController.store.form()
                        : DeliveryZoneController.update.form(area.id))}
                    options={{ preserveScroll: true, preserveState: true }}
                    onSuccess={onSaved}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <FormField
                                label={t('address.fields.district')}
                                error={errors.district}
                                required
                            >
                                {(field) => (
                                    <>
                                        <SearchSelect
                                            id={field.id}
                                            value={district}
                                            options={zones.districts.map(
                                                (one) => ({
                                                    id: String(one.id),
                                                    label:
                                                        locale === 'bn'
                                                            ? one.name.bn
                                                            : one.name.en,
                                                    words: [
                                                        one.name.en,
                                                        one.name.bn,
                                                        ...one.aliases,
                                                    ],
                                                }),
                                            )}
                                            onSelect={(option) =>
                                                setDistrict(option.id)
                                            }
                                            placeholder={t(
                                                'address.select.district',
                                            )}
                                        />
                                        <input
                                            type="hidden"
                                            name="district"
                                            value={district}
                                        />
                                    </>
                                )}
                            </FormField>

                            <FormField
                                label={t('delivery_zones.areas.name_en')}
                                error={errors.name_en}
                                required
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="name_en"
                                        maxLength={120}
                                        defaultValue={area?.name.en ?? ''}
                                        placeholder={t('placeholder.area')}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t('delivery_zones.areas.name_bn')}
                                error={errors.name_bn}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="name_bn"
                                        maxLength={120}
                                        defaultValue={area?.name_bn ?? ''}
                                        placeholder={t('placeholder.area_bn')}
                                    />
                                )}
                            </FormField>

                            {area === null ? (
                                <FormField
                                    label={t('delivery_zones.zone')}
                                    error={errors.zone}
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            name="zone"
                                            defaultValue=""
                                        >
                                            <option value="">
                                                {t(
                                                    'delivery_zones.same_as_district',
                                                )}
                                            </option>
                                            {zones.codes.map((code) => (
                                                <option key={code} value={code}>
                                                    {t(
                                                        `status.delivery_area.${code}`,
                                                    )}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                    )}
                                </FormField>
                            ) : (
                                <FormField
                                    label={t('delivery_zones.areas.status')}
                                    info={t('delivery_zones.areas.status_help')}
                                    error={errors.is_active}
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            name="is_active"
                                            defaultValue={
                                                area.is_active ? '1' : '0'
                                            }
                                        >
                                            <option value="1">
                                                {t('common.saved.on')}
                                            </option>
                                            <option value="0">
                                                {t('common.saved.off')}
                                            </option>
                                        </NativeSelect>
                                    )}
                                </FormField>
                            )}

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onClose}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <SubmitButton processing={processing}>
                                    {t('common.actions.save')}
                                </SubmitButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
