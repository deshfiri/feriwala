import { Form } from '@inertiajs/react';
import { useState, type ComponentProps } from 'react';
import { Ban, CalendarClock, RotateCcw } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import LengthFields, {
    type LengthChoice,
    type LengthOption,
} from '@/components/restrictions/length-fields';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { formatRestrictionEnd } from '@/lib/restrictions';

/** What staff see of a suspension, and may choose for one (D149). */
export type Suspension = {
    suspended: boolean;
    /** When it ends by itself; null until it is lifted. */
    until: string | null;
    lengths: LengthOption[];
};

type SuspensionMode = 'suspend' | 'change' | 'reactivate';

const MODES: SuspensionMode[] = ['suspend', 'change', 'reactivate'];

const ICONS = { suspend: Ban, change: CalendarClock, reactivate: RotateCcw };

/** Open-ended unless a period is chosen, as a suspension always was. */
const UNTIL_REMOVED: LengthChoice = { length: 'until_removed', ends_at: '' };

type FormTarget = Pick<ComponentProps<typeof Form>, 'action' | 'method'>;

/**
 * Suspending a partner or a vendor, for a period or until it is lifted (D149),
 * giving a suspension another end, and lifting one (§5.3): the buttons at the top
 * of both pages and the one pop-up behind them. Only what the server says may
 * happen now is offered.
 *
 * The reason is the record and is never shown to the account holder; the note is
 * what they are sent (§7.3). The labels say so, and the pop-up explains nothing
 * else (owner, 2026-12-29).
 */
export default function SuspensionControls({
    can,
    forms,
    noteName,
    suspension,
}: {
    can: Record<SuspensionMode, boolean>;
    /** Where each goes: the partner's or the vendor's routes. */
    forms: Record<SuspensionMode, FormTarget>;
    /** What those routes call the note for the account holder. */
    noteName: 'feedback' | 'note';
    suspension: Suspension;
}) {
    const { t } = useTranslation();
    const end = useSuspensionEnd();
    const [open, setOpen] = useState(false);
    // Kept while the pop-up closes, so it does not change under the eye.
    const [mode, setMode] = useState<SuspensionMode>('suspend');
    // The one line worth reading first: the end that is being changed.
    const now =
        mode === 'change'
            ? t('account.suspension.ends_now', { end: end(suspension.until) })
            : null;

    return (
        <>
            {MODES.filter((each) => can[each]).map((each) => {
                const Icon = ICONS[each];

                return (
                    <Button
                        key={each}
                        size="sm"
                        variant={each === 'reactivate' ? 'default' : 'outline'}
                        onClick={() => {
                            setMode(each);
                            setOpen(true);
                        }}
                        data-test={`open-suspension-${each}`}
                    >
                        <Icon aria-hidden="true" className="size-4" />
                        {t(`account.suspension.${each}_action`)}
                    </Button>
                );
            })}

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    className="sm:max-w-md"
                    {...(now === null && { 'aria-describedby': undefined })}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t(`account.suspension.${mode}_title`)}
                        </DialogTitle>
                        {now !== null && (
                            <DialogDescription>{now}</DialogDescription>
                        )}
                    </DialogHeader>
                    {/* Mounted with the pop-up, so each opening starts afresh. */}
                    <SuspensionForm
                        mode={mode}
                        form={forms[mode]}
                        noteName={noteName}
                        suspension={suspension}
                        onDone={() => setOpen(false)}
                    />
                </DialogContent>
            </Dialog>
        </>
    );
}

function SuspensionForm({
    mode,
    form,
    noteName,
    suspension,
    onDone,
}: {
    mode: SuspensionMode;
    form: FormTarget;
    noteName: 'feedback' | 'note';
    suspension: Suspension;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const [choice, setChoice] = useState(UNTIL_REMOVED);
    const label = t(
        `account.suspension.${mode === 'change' ? 'change_save' : `${mode}_action`}`,
    );

    return (
        <Form
            {...form}
            options={{ preserveScroll: true }}
            transform={(data) =>
                mode === 'reactivate' ? data : { ...data, ...choice }
            }
            onSuccess={onDone}
            className="space-y-4"
        >
            {({ errors, processing }) => (
                <>
                    {mode !== 'reactivate' && (
                        <LengthFields
                            lengths={suspension.lengths}
                            value={choice}
                            onChange={setChoice}
                            lengthError={errors.length}
                            endError={errors.ends_at}
                        />
                    )}
                    <FormField
                        label={t('account.suspension.reason')}
                        error={errors.reason}
                        required
                    >
                        {(field) => (
                            <ReasonTextarea
                                {...field}
                                context={
                                    mode === 'suspend'
                                        ? 'account_suspend'
                                        : mode === 'change'
                                          ? 'restriction_change'
                                          : 'account_reactivate'
                                }
                                name="reason"
                                rows={3}
                                required
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('account.suspension.feedback')}
                        error={errors[noteName]}
                    >
                        {(field) => (
                            <Input
                                {...field}
                                name={noteName}
                                maxLength={1000}
                                placeholder={t('placeholder.their_note')}
                            />
                        )}
                    </FormField>
                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onDone}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        {mode === 'suspend' ? (
                            <ConfirmButton
                                type="submit"
                                variant="destructive"
                                disabled={processing}
                                aria-busy={processing || undefined}
                                confirm={{
                                    title: t(
                                        'account.suspension.suspend_confirm',
                                    ),
                                    description: t(
                                        'account.suspension.suspend_confirm_description',
                                    ),
                                    confirmLabel: label,
                                }}
                                data-test="suspension-submit"
                            >
                                {processing && <Spinner className="size-3.5" />}
                                {label}
                            </ConfirmButton>
                        ) : (
                            <SubmitButton
                                processing={processing}
                                data-test="suspension-submit"
                            >
                                {label}
                            </SubmitButton>
                        )}
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}

/** "Until 5 Jan 2027, 3:00 PM", or "Until removed". */
function useSuspensionEnd() {
    const { t, locale } = useTranslation();

    return (until: string | null) =>
        until === null
            ? t('account.suspension.until_removed')
            : t('account.suspension.until', {
                  date: formatRestrictionEnd(until, locale),
              });
}

/** Beside the status of a suspended account: until when it is. */
export function SuspensionEnd({ suspension }: { suspension: Suspension }) {
    const end = useSuspensionEnd();

    return suspension.suspended ? (
        <span
            className="text-muted-foreground text-xs"
            data-test="suspension-end"
        >
            {end(suspension.until)}
        </span>
    ) : null;
}
