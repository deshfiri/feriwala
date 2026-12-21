import { Form } from '@inertiajs/react';
import SearchWordController from '@/actions/App/Http/Controllers/Admin/SearchWordController';
import SubmitButton from '@/components/forms/submit-button';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { WordGroup } from './search-words';

/** Writing one line of words that mean the same. */
export default function SearchWordsDialog({
    open,
    group,
    onClose,
}: {
    open: boolean;
    group: WordGroup | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            group
                                ? 'catalog.search_words.edit_title'
                                : 'catalog.search_words.create_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t('catalog.search_words.dialog_description')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...(group
                        ? SearchWordController.update.form(group.id)
                        : SearchWordController.store.form())}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="space-y-5"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="search-words">
                                    {t('catalog.search_words.words')}
                                </Label>
                                <Textarea
                                    id="search-words"
                                    name="words"
                                    rows={3}
                                    required
                                    maxLength={1500}
                                    defaultValue={group?.words.join(', ') ?? ''}
                                    aria-invalid={
                                        errors.words ? true : undefined
                                    }
                                />
                                <InputError message={errors.words} />
                            </div>
                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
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
