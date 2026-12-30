import { Form } from '@inertiajs/react';
import { createContext, useContext, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { Pencil, Plus, X } from '@/components/icons';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type SummaryItem = {
    /** Left out where the value (a picture) needs no name. */
    label?: string;
    /** Yes/no reads as On/Off; nothing reads as Not set. */
    value: ReactNode;
    wide?: boolean;
};

const CloseContext = createContext<() => void>(() => {});

/** Closes the card it is in: for a form that does its own saving. */
export const useCloseCard = () => useContext(CloseContext);

/**
 * Settings that read as what is saved until somebody presses Edit.
 *
 * Closed: the title with its state beside it, and the saved values. Edit, at
 * the end of the title's row at every width, opens the form with
 * those values in it; a successful save ({@link EditForm}) closes it again, and
 * Cancel throws away what was typed. The form is mounted only while open, so
 * each opening starts from what is saved.
 */
export default function EditCard({
    title,
    description,
    info,
    badge,
    summary = [],
    canEdit = true,
    adding = false,
    editLabel,
    after,
    className,
    headingLevel,
    defaultOpen = false,
    leading,
    extraActions,
    children,
}: {
    title: string;
    /** Shown while editing only, so a saved card stays clean. */
    description?: string;
    /** A rule of these settings, behind a mark beside the title while editing. */
    info?: string;
    badge?: ReactNode;
    summary?: (SummaryItem | false | null | undefined)[];
    canEdit?: boolean;
    /** The card adds something new rather than changing what is saved. */
    adding?: boolean;
    editLabel?: string;
    /** Always there, under the form or the summary: a list, another action. */
    after?: ReactNode;
    className?: string;
    headingLevel?: 'h2' | 'h3';
    /** Opens on the form: a page somebody was sent to only to fill it in. */
    defaultOpen?: boolean;
    /** Before the title: a photo or a logo. */
    leading?: ReactNode;
    /** More buttons before Edit: changing the photo. */
    extraActions?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(defaultOpen);
    const items = summary.filter((item): item is SummaryItem => Boolean(item));
    const label =
        editLabel ?? t(adding ? 'common.actions.add' : 'common.actions.edit');
    const Icon = adding ? Plus : Pencil;
    const showsBody = open || items.length > 0 || Boolean(after);

    const read = (value: ReactNode) => {
        if (typeof value === 'boolean') {
            return t(value ? 'common.saved.on' : 'common.saved.off');
        }

        return value === null || value === undefined || value === '' ? (
            <span className="text-muted-foreground font-normal">
                {t('common.saved.not_set')}
            </span>
        ) : (
            value
        );
    };

    return (
        <SectionCard
            title={title}
            description={open ? description : undefined}
            info={open ? info : undefined}
            headingLevel={headingLevel}
            className={className}
            contentClassName={cn(!showsBody && 'hidden')}
            badge={badge}
            leading={leading}
            actionsInline
            actions={
                (extraActions || canEdit) && (
                    <>
                        {extraActions}
                        {canEdit && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                aria-expanded={open}
                                aria-label={`${open ? t('common.actions.cancel') : label}: ${title}`}
                                onClick={() => setOpen(!open)}
                            >
                                {open ? (
                                    <X aria-hidden="true" />
                                ) : (
                                    <Icon aria-hidden="true" />
                                )}
                                {open ? t('common.actions.cancel') : label}
                            </Button>
                        )}
                    </>
                )
            }
        >
            {open ? (
                <CloseContext value={() => setOpen(false)}>
                    {children}
                </CloseContext>
            ) : (
                items.length > 0 && (
                    <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        {items.map((item, index) => (
                            <div
                                key={item.label ?? index}
                                className={cn(
                                    'min-w-0',
                                    item.wide && 'sm:col-span-2',
                                )}
                            >
                                {item.label && (
                                    <dt className="text-muted-foreground text-xs font-medium">
                                        {item.label}
                                    </dt>
                                )}
                                <dd className="text-foreground text-sm font-medium wrap-anywhere">
                                    {read(item.value)}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )
            )}
            {after && (
                <div
                    className={cn((open || items.length > 0) && 'mt-4 sm:mt-5')}
                >
                    {after}
                </div>
            )}
        </SectionCard>
    );
}

/** A form inside an EditCard: saving it closes the card. */
export const EditForm = (({
    onSuccess,
    ...props
}: ComponentProps<typeof Form>) => {
    const close = useCloseCard();

    return (
        <Form
            {...props}
            onSuccess={(page) => {
                onSuccess?.(page);
                close();
            }}
        />
    );
}) as typeof Form;

/**
 * Save at the foot of a form in an EditCard. Cancel is the card's own button,
 * at the end of its title row, as on every edit card.
 */
export function EditFormActions({
    processing,
    saveLabel,
    testId,
}: {
    processing: boolean;
    saveLabel: string;
    testId?: string;
}) {
    return (
        <div className="pt-2">
            <Button
                type="submit"
                disabled={processing}
                data-test={testId}
                className="w-full sm:w-auto"
            >
                {processing && <Spinner />}
                {saveLabel}
            </Button>
        </div>
    );
}
