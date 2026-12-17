import { Form } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import KycUpdateRequestController from '@/actions/App/Http/Controllers/Admin/KycUpdateRequestController';
import NativeSelect from '@/components/forms/native-select';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import ReasonTextarea from '@/components/forms/reason-textarea';

/**
 * One thing that can be asked for again (Project Owner, 2026-12-17): identity
 * as one (whichever document they choose, with the selfie), and each business
 * document on its own (trade licence, proof of address, TIN, BIN).
 */
export type VerificationItem = {
    key: string;
    name: string;
    /** What it covers: "National ID, Passport or Driving Licence, and a selfie". */
    detail: string | null;
};

/** A batch the request may be made on, with what it can ask for. */
export type RequestBatch = {
    id: string;
    name: string;
    is_default: boolean;
    items: VerificationItem[];
};

export type ConsequenceOption = {
    value: string;
    label: string;
    applies_before_deadline: boolean;
};

/** Stored as nothing, because operationally it *is* nothing. */
const WARNING_ONLY = 'warning_only';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    accountId: string;
    consequenceOptions: ConsequenceOption[];
    /** The batches this request may be made on, the default first (D30). */
    batches: RequestBatch[];
    /** May choose a batch other than the default (its own permission). */
    canChooseBatch?: boolean;
};

/**
 * Ask a trading business for fresh KYC (§7.2, FD-1).
 *
 * Two texts, because they go to different readers and only one of them is ever
 * shown to the account holder. The internal reason is for the audit trail; the
 * instructions travel with the notification, and a request that says only
 * "update your verification" comes back with the same documents attached.
 *
 * Every applicable document starts selected, which is the common case — this is
 * a periodic re-verification more often than a single expired licence. Clearing
 * the lot is refused rather than read as "everything", because a request for
 * nothing is not something an administrator means.
 *
 * Consequences (§7.4) start at "notify only" and stay there unless somebody
 * chooses otherwise. The default has to be the harmless one: a business that
 * has been asked a question has not been found guilty of anything, and a
 * dialog that pre-ticked a restriction would impose one every time an
 * administrator skimmed past this section.
 */
export default function RequestKycUpdateDialog({
    open,
    onOpenChange,
    accountId,
    consequenceOptions,
    batches,
    canChooseBatch = false,
}: Props) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<string[]>([]);
    const [consequences, setConsequences] = useState<string[]>([]);
    // Empty means "no choice": the default batch.
    const [batch, setBatch] = useState('');
    const current =
        batches.find((one) => one.id === batch) ??
        batches.find((one) => one.is_default) ??
        null;
    const items = current?.items ?? [];

    // Re-seeded each time it opens, or another batch is chosen, so a cancelled
    // edit does not carry into the next request.
    useEffect(() => {
        if (open) {
            setConsequences([]);
            setBatch('');
        }
    }, [open]);

    useEffect(() => {
        if (open) {
            setSelected(items.map((item) => item.key));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, current?.id]);

    /*
     * "Notify only" is the absence of the others, not a peer of them. Ticking
     * it clears the restrictions; ticking a restriction clears it. Letting
     * both stand would post a round that says "do nothing" and "stop their
     * orders" in the same breath.
     */
    const toggleConsequence = (value: string) =>
        setConsequences((current) => {
            if (value === WARNING_ONLY) {
                return current.includes(WARNING_ONLY) ? [] : [WARNING_ONLY];
            }

            const withoutWarning = current.filter(
                (one) => one !== WARNING_ONLY,
            );

            return withoutWarning.includes(value)
                ? withoutWarning.filter((one) => one !== value)
                : [...withoutWarning, value];
        });

    const toggle = (key: string) =>
        setSelected((now) =>
            now.includes(key)
                ? now.filter((one) => one !== key)
                : [...now, key],
        );
    const allSelected = items.length > 0 && selected.length === items.length;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('account.kyc_update.title')}</DialogTitle>
                    <DialogDescription>
                        {t('account.kyc_update.description')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...KycUpdateRequestController.form(accountId)}
                    onSuccess={() => onOpenChange(false)}
                    className="space-y-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="space-y-1.5">
                                <Label htmlFor="reason">
                                    {t('account.kyc_update.reason')}
                                </Label>
                                <ReasonTextarea
                                    context="kyc_update_request"
                                    id="reason"
                                    name="reason"
                                    rows={2}
                                    required
                                    maxLength={1000}
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-hidden"
                                />
                                <p className="text-muted-foreground text-xs">
                                    {t('account.kyc_update.reason_help')}
                                </p>
                                <InputError message={errors.reason} />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="instructions">
                                    {t('account.kyc_update.instructions')}
                                </Label>
                                <textarea
                                    id="instructions"
                                    name="instructions"
                                    rows={3}
                                    required
                                    maxLength={1000}
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-hidden"
                                />
                                <p className="text-muted-foreground text-xs">
                                    {t('account.kyc_update.instructions_help')}
                                </p>
                                <InputError message={errors.instructions} />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="deadline">
                                    {t('account.kyc_update.deadline')}
                                </Label>
                                <Input
                                    id="deadline"
                                    name="deadline"
                                    type="date"
                                    // The server refuses a past date too; this
                                    // stops the calendar offering one at all.
                                    min={new Date(Date.now() + 86400000)
                                        .toISOString()
                                        .slice(0, 10)}
                                />
                                <p className="text-muted-foreground text-xs">
                                    {t('account.kyc_update.deadline_help')}
                                </p>
                                <InputError message={errors.deadline} />
                            </div>

                            {canChooseBatch && batches.length > 1 && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="batch">
                                        {t('kyc.assign.label')}
                                    </Label>
                                    <NativeSelect
                                        id="batch"
                                        name="batch"
                                        value={batch}
                                        onChange={(event) =>
                                            setBatch(event.target.value)
                                        }
                                    >
                                        <option value="">
                                            {batches.some(
                                                (one) => one.is_default,
                                            )
                                                ? t('kyc.assign.use_default')
                                                : t('kyc.assign.use_earlier')}
                                        </option>
                                        {batches.map((option) => (
                                            <option
                                                key={option.id}
                                                value={option.id}
                                            >
                                                {option.name}
                                                {option.is_default
                                                    ? ` (${t('kyc.builder.default_badge')})`
                                                    : ''}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <p className="text-muted-foreground text-xs">
                                        {t('kyc.assign.partner_help')}
                                    </p>
                                    <InputError message={errors.batch} />
                                </div>
                            )}

                            {/* What to ask for again: identity as one, each
                                business document on its own. */}
                            <fieldset className="space-y-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <legend className="text-sm font-medium">
                                        {t('account.kyc_update.verifications')}
                                    </legend>
                                    {items.length > 1 && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                setSelected(
                                                    allSelected
                                                        ? []
                                                        : items.map(
                                                              (item) =>
                                                                  item.key,
                                                          ),
                                                )
                                            }
                                        >
                                            {allSelected
                                                ? t(
                                                      'account.kyc_update.clear_all',
                                                  )
                                                : t(
                                                      'account.kyc_update.select_all',
                                                  )}
                                        </Button>
                                    )}
                                </div>
                                {items.length === 0 ? (
                                    <Notice tone="warning">
                                        {t(
                                            'account.kyc_update.verifications_none',
                                        )}
                                    </Notice>
                                ) : (
                                    <>
                                        <ChoiceList
                                            kind="checkbox"
                                            label={t(
                                                'account.kyc_update.verifications',
                                            )}
                                            stacked
                                            data-test="kyc-update-verifications"
                                        >
                                            {items.map((item) => (
                                                <ChoiceRow
                                                    key={item.key}
                                                    kind="checkbox"
                                                    value={item.key}
                                                    checked={selected.includes(
                                                        item.key,
                                                    )}
                                                    onPick={() =>
                                                        toggle(item.key)
                                                    }
                                                    title={item.name}
                                                    description={
                                                        item.detail ?? undefined
                                                    }
                                                />
                                            ))}
                                        </ChoiceList>
                                        {/* Posted only when narrowed: everything
                                            ticked asks for the whole batch. */}
                                        {(selected.length < items.length
                                            ? selected
                                            : []
                                        ).map((key) => (
                                            <input
                                                key={key}
                                                type="hidden"
                                                name="items[]"
                                                value={key}
                                            />
                                        ))}
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'account.kyc_update.verifications_help',
                                            )}
                                        </p>
                                        <InputError message={errors.items} />
                                    </>
                                )}
                            </fieldset>

                            <fieldset className="space-y-2">
                                <legend className="text-sm font-medium">
                                    {t('account.kyc_update.consequences')}
                                </legend>

                                <p className="text-muted-foreground text-xs">
                                    {t('account.kyc_update.consequences_help')}
                                </p>

                                <ChoiceList
                                    kind="checkbox"
                                    label={t('account.kyc_update.consequences')}
                                    stacked
                                    data-test="kyc-update-consequences"
                                >
                                    {consequenceOptions.map((option) => (
                                        <ChoiceRow
                                            key={option.value}
                                            kind="checkbox"
                                            value={option.value}
                                            checked={consequences.includes(
                                                option.value,
                                            )}
                                            onPick={() =>
                                                toggleConsequence(option.value)
                                            }
                                            title={option.label}
                                            // Never colour alone (§33.9): the
                                            // timing is spelled out.
                                            description={
                                                !option.applies_before_deadline &&
                                                option.value !== WARNING_ONLY
                                                    ? t(
                                                          'account.kyc_update.after_deadline_only',
                                                      )
                                                    : undefined
                                            }
                                        />
                                    ))}
                                </ChoiceList>

                                {/* Posted as the real field; the checkboxes
                                    above drive it. "Notify only" is deliberately
                                    not posted — it stores as nothing. */}
                                {consequences
                                    .filter((one) => one !== WARNING_ONLY)
                                    .map((value) => (
                                        <input
                                            key={value}
                                            type="hidden"
                                            name="consequences[]"
                                            value={value}
                                        />
                                    ))}

                                <InputError message={errors.consequences} />
                            </fieldset>

                            {/*
                             * The confirmation is a statement of consequence
                             * rather than a second "are you sure": what makes
                             * this hard to undo is that somebody is told.
                             */}
                            <Notice tone="warning" inset role="status">
                                {t('account.kyc_update.confirm')}
                            </Notice>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('account.kyc_update.cancel')}
                                </Button>

                                <Button
                                    type="submit"
                                    disabled={
                                        processing ||
                                        items.length === 0 ||
                                        selected.length === 0
                                    }
                                >
                                    {processing && <Spinner />}
                                    {processing
                                        ? t('account.kyc_update.sending')
                                        : t('account.kyc_update.submit')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
