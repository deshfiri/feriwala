import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import MemberPicker from '@/components/support/member-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import SupportSettingsController from '@/actions/App/Http/Controllers/Admin/SupportSettingsController';
import { index as supportIndex } from '@/routes/admin/support';
import type { SupportOption } from '@/types/support';

type Department = {
    id: string;
    name: string;
    description: string | null;
    is_active: boolean;
    members: SupportOption[];
};

type Category = {
    id: string;
    name: string;
    name_bn: string | null;
    department: string | null;
    related_kinds: string[];
    is_active: boolean;
};

type Props = {
    departments: Department[];
    categories: Category[];
    agents: SupportOption[];
    relatedKinds: string[];
};

/**
 * Who works support, and where each kind of ticket goes. Departments and
 * categories are switched off rather than deleted, so old tickets keep
 * pointing at something real.
 */
export default function SupportSettings({
    departments,
    categories,
    agents,
    relatedKinds,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('nav.support_settings')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('nav.support_settings')}
                    description={t('support.settings.description')}
                    back={{
                        href: supportIndex(),
                        label: t('support.back_queue'),
                    }}
                />

                <SectionCard
                    title={t('support.settings.departments')}
                    description={t('support.settings.departments_help')}
                >
                    <div className="grid gap-6">
                        {departments.map((department) => (
                            <Form
                                key={department.id}
                                {...SupportSettingsController.updateDepartment.form(
                                    department.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="grid gap-3 rounded-lg border p-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="flex items-center justify-between gap-3">
                                            <Input
                                                name="name"
                                                defaultValue={department.name}
                                                aria-label={t(
                                                    'support.settings.name',
                                                )}
                                                maxLength={120}
                                                required
                                            />
                                            {!department.is_active && (
                                                <StatusPill
                                                    tone="neutral"
                                                    label={t(
                                                        'support.settings.off',
                                                    )}
                                                />
                                            )}
                                        </div>
                                        <InputError message={errors.name} />
                                        <Input
                                            name="description"
                                            defaultValue={
                                                department.description ?? ''
                                            }
                                            placeholder={t(
                                                'support.settings.description_placeholder',
                                            )}
                                            maxLength={1000}
                                        />
                                        <div className="grid gap-1">
                                            <span className="text-xs font-medium">
                                                {t('support.settings.members')}
                                            </span>
                                            <MemberPicker
                                                people={agents}
                                                initial={department.members.map(
                                                    (member) => member.value,
                                                )}
                                            />
                                            <InputError
                                                message={errors.members}
                                            />
                                        </div>
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value="0"
                                            />
                                            <input
                                                type="checkbox"
                                                name="is_active"
                                                value="1"
                                                defaultChecked={
                                                    department.is_active
                                                }
                                                className="accent-brand"
                                            />
                                            {t('support.settings.active')}
                                        </label>
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                            className="w-fit"
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ))}

                        <Form
                            {...SupportSettingsController.storeDepartment.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-2"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <Label htmlFor="new-department">
                                        {t('support.settings.add_department')}
                                    </Label>
                                    <div className="flex gap-2">
                                        <Input
                                            id="new-department"
                                            name="name"
                                            maxLength={120}
                                            required
                                        />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.add')}
                                        </Button>
                                    </div>
                                    <InputError message={errors.name} />
                                </>
                            )}
                        </Form>
                    </div>
                </SectionCard>

                <SectionCard
                    title={t('support.settings.categories')}
                    description={t('support.settings.categories_help')}
                >
                    <div className="grid gap-4">
                        {categories.map((category) => (
                            <Form
                                key={category.id}
                                {...SupportSettingsController.updateCategory.form(
                                    category.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="grid gap-3 rounded-lg border p-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            <Input
                                                name="name"
                                                defaultValue={category.name}
                                                aria-label={t(
                                                    'support.settings.name',
                                                )}
                                                maxLength={120}
                                                required
                                            />
                                            <Input
                                                name="name_bn"
                                                defaultValue={
                                                    category.name_bn ?? ''
                                                }
                                                aria-label={t(
                                                    'support.settings.name_bn',
                                                )}
                                                placeholder={t(
                                                    'support.settings.name_bn',
                                                )}
                                                maxLength={120}
                                            />
                                        </div>
                                        <InputError message={errors.name} />
                                        <NativeSelect
                                            name="department"
                                            aria-label={t(
                                                'support.fields.department',
                                            )}
                                            defaultValue={
                                                category.department ?? ''
                                            }
                                        >
                                            <option value="">
                                                {t('support.settings.unrouted')}
                                            </option>
                                            {departments.map((department) => (
                                                <option
                                                    key={department.id}
                                                    value={department.id}
                                                >
                                                    {department.name}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                        <fieldset className="flex flex-wrap gap-3">
                                            <legend className="mb-1 text-xs font-medium">
                                                {t('support.settings.related')}
                                            </legend>
                                            {relatedKinds.map((kind) => (
                                                <label
                                                    key={kind}
                                                    className="flex items-center gap-2 text-sm"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        name="related_kinds[]"
                                                        value={kind}
                                                        defaultChecked={category.related_kinds.includes(
                                                            kind,
                                                        )}
                                                        className="accent-brand"
                                                    />
                                                    {t(
                                                        `support.related.${kind}`,
                                                    )}
                                                </label>
                                            ))}
                                        </fieldset>
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value="0"
                                            />
                                            <input
                                                type="checkbox"
                                                name="is_active"
                                                value="1"
                                                defaultChecked={
                                                    category.is_active
                                                }
                                                className="accent-brand"
                                            />
                                            {t('support.settings.active')}
                                        </label>
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                            className="w-fit"
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ))}
                    </div>
                </SectionCard>
            </PageContainer>
        </>
    );
}

SupportSettings.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: supportIndex() }],
};
