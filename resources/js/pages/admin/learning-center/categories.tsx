import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    FolderTree,
    Pencil,
    Plus,
    Trash2,
} from '@/components/icons';
import LearningCategoryController from '@/actions/App/Http/Controllers/Admin/LearningCategoryController';
import FormField from '@/components/forms/form-field';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/learning-center/categories';

type Category = {
    id: string;
    name: string;
    name_bn: string | null;
    enabled: boolean;
    videos: number;
    published: number;
};

type Props = {
    categories: Category[];
    can: { create: boolean; edit: boolean; delete: boolean };
};

/**
 * The Learning Center's categories (decided 2026-12-14): in the order Partners
 * see them, each with its videos, turned on and off, renamed in both
 * languages, and deleted only when empty.
 */
export default function LearningCategories({ categories, can }: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [editing, setEditing] = useState<Category | 'new' | null>(null);

    const move = (category: Category, direction: 'up' | 'down') =>
        router.post(
            LearningCategoryController.move.url(category.id),
            { direction },
            { preserveScroll: true },
        );

    const toggle = async (category: Category, enabled: boolean) => {
        if (!enabled) {
            const asked = await confirm({
                title: t('learning.admin.categories.disable_title'),
                description: t('learning.admin.categories.disable_body'),
                destructive: true,
            });

            if (!asked) {
                return;
            }
        }

        router.post(
            LearningCategoryController.toggle.url(category.id),
            { enabled: enabled ? 1 : 0 },
            { preserveScroll: true },
        );
    };

    const remove = async (category: Category) => {
        const asked = await confirm({
            title: t('learning.admin.categories.delete_title'),
            description: t('learning.admin.categories.delete_body'),
            confirmLabel: t('learning.admin.categories.delete'),
            destructive: true,
        });

        if (asked) {
            router.delete(LearningCategoryController.destroy.url(category.id), {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title={t('learning.admin.categories.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('learning.admin.categories.title')}
                    actions={
                        can.create ? (
                            <Button onClick={() => setEditing('new')}>
                                <Plus aria-hidden="true" />
                                {t('learning.admin.categories.add')}
                            </Button>
                        ) : undefined
                    }
                />

                {categories.length === 0 ? (
                    <EmptyState
                        icon={FolderTree}
                        title={t('learning.admin.categories.empty')}
                    />
                ) : (
                    <SectionCard contentClassName="p-0">
                        <ul className="divide-y">
                            {categories.map((category, position) => (
                                <li
                                    key={category.id}
                                    // On a phone the name has the first line to
                                    // itself; the check box and the buttons
                                    // follow, the buttons at the end of a line.
                                    className="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-5"
                                >
                                    <div className="min-w-0 flex-1 max-sm:basis-full">
                                        <p className="truncate font-medium">
                                            {category.name}
                                        </p>
                                        <p className="text-muted-foreground text-xs">
                                            {[
                                                category.name_bn,
                                                t(
                                                    'learning.admin.categories.videos',
                                                    { count: category.videos },
                                                ),
                                                t(
                                                    'learning.admin.categories.published',
                                                    {
                                                        count: category.published,
                                                    },
                                                ),
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                    </div>

                                    {can.edit && (
                                        <label className="flex items-center gap-2 text-sm">
                                            <Checkbox
                                                checked={category.enabled}
                                                onCheckedChange={(checked) =>
                                                    void toggle(
                                                        category,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            {t(
                                                'learning.admin.categories.enabled',
                                            )}
                                        </label>
                                    )}

                                    <div className="flex items-center gap-1 max-sm:ml-auto">
                                        {can.edit && (
                                            <>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={position === 0}
                                                    onClick={() =>
                                                        move(category, 'up')
                                                    }
                                                    aria-label={t(
                                                        'learning.admin.categories.move_up',
                                                        { name: category.name },
                                                    )}
                                                >
                                                    <ArrowUp aria-hidden="true" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={
                                                        position ===
                                                        categories.length - 1
                                                    }
                                                    onClick={() =>
                                                        move(category, 'down')
                                                    }
                                                    aria-label={t(
                                                        'learning.admin.categories.move_down',
                                                        { name: category.name },
                                                    )}
                                                >
                                                    <ArrowDown aria-hidden="true" />
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    onClick={() =>
                                                        setEditing(category)
                                                    }
                                                    aria-label={t(
                                                        'learning.admin.categories.edit',
                                                    )}
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </Button>
                                            </>
                                        )}
                                        {can.delete && (
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="text-danger"
                                                disabled={category.videos > 0}
                                                onClick={() =>
                                                    void remove(category)
                                                }
                                                aria-label={t(
                                                    'learning.admin.categories.delete',
                                                )}
                                            >
                                                <Trash2 aria-hidden="true" />
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}
            </PageContainer>

            <CategoryDialog
                category={editing}
                onClose={() => setEditing(null)}
            />
        </>
    );
}

function CategoryDialog({
    category,
    onClose,
}: {
    category: Category | 'new' | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const existing = category !== null && category !== 'new' ? category : null;

    return (
        <Dialog
            open={category !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {existing
                            ? t('learning.admin.categories.edit_title')
                            : t('learning.admin.categories.create_title')}
                    </DialogTitle>
                </DialogHeader>
                {category !== null && (
                    <Form
                        key={existing?.id ?? 'new'}
                        {...(existing
                            ? LearningCategoryController.update.form(
                                  existing.id,
                              )
                            : LearningCategoryController.store.form())}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <FormField
                                    label={t('learning.admin.categories.name')}
                                    error={errors.name}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="name"
                                            defaultValue={existing?.name ?? ''}
                                            maxLength={120}
                                            placeholder={t(
                                                'placeholder.learning_category',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t(
                                        'learning.admin.categories.name_bn',
                                    )}
                                    error={errors.name_bn}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="name_bn"
                                            defaultValue={
                                                existing?.name_bn ?? ''
                                            }
                                            maxLength={120}
                                            placeholder={t(
                                                'placeholder.learning_category_bn',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={onClose}
                                    >
                                        {t('learning.admin.categories.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {t('learning.admin.categories.save')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                )}
            </DialogContent>
        </Dialog>
    );
}

LearningCategories.layout = {
    breadcrumbs: [{ title: 'nav.learning_categories', href: index() }],
};
