import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/** What one website SMS costs a partner (D42), set by Banij. */
export default function SmsPriceCard({
    price,
    canManage,
    form,
}: {
    price: Money;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canManage}
            summary={[
                { label: t('messaging.price.label'), value: price.formatted },
            ]}
            title={t('messaging.price.title')}
            info={t('messaging.price.description')}
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
                className="flex flex-wrap items-end gap-2"
            >
                {({ processing, errors }) => (
                    <>
                        <FormField
                            label={t('messaging.price.label')}
                            error={errors.price}
                            className="w-48"
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="price"
                                    inputMode="decimal"
                                    defaultValue={price.amount}
                                    disabled={!canManage}
                                    placeholder="0.50"
                                />
                            )}
                        </FormField>
                        {canManage && (
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                {t('messaging.price.save')}
                            </Button>
                        )}
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
