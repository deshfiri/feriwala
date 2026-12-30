import { useCallback, useEffect, useRef, useState } from 'react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import FormField from '@/components/forms/form-field';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * Which coupon the side panel holds, and whether it is showing. The panel
 * stays mounted while it slides away, so `target` outlives `open`; `key`
 * changes on every opening, so a form keyed by it starts afresh each time,
 * scrolled to its top.
 */
export type CouponDrawer<T> = {
    open: boolean;
    target: T | null;
    key: number;
    show: (target: T) => void;
    hide: () => void;
};

export function useCouponDrawer<T>(): CouponDrawer<T> {
    const [state, setState] = useState<{
        open: boolean;
        target: T | null;
        key: number;
    }>({ open: false, target: null, key: 0 });

    const show = useCallback(
        (target: T) =>
            setState((current) => ({
                open: true,
                target,
                key: current.key + 1,
            })),
        [],
    );
    const hide = useCallback(
        () => setState((current) => ({ ...current, open: false })),
        [],
    );

    return { ...state, show, hide };
}

/**
 * Every coupon's form, package, wholesale or a partner's website coupon, in
 * one side panel from the right (owner, 2026-12-25): a fixed header with the
 * title and the cross, the fields scrolling on their own, and a fixed footer
 * with Cancel and the button that saves, so both are always in reach. The
 * whole width of a phone.
 *
 * Closing with changes not saved asks first. While it saves, it cannot be
 * closed or sent twice. When the server marks fields, a notice says so and the
 * first marked field is brought into view.
 */
export default function CouponFormSidebar({
    open,
    onClose,
    editing,
    description,
    dirty,
    processing,
    errors,
    onSubmit,
    children,
    title,
    submitLabel,
    aside,
    'data-test': dataTest = 'coupon-drawer',
}: {
    open: boolean;
    onClose: () => void;
    /** Changing a coupon rather than making one. */
    editing: boolean;
    /** In place of "Create coupon" or "Edit coupon", for another form in the same panel. */
    title?: string;
    /** In place of "Create coupon" or "Save changes". */
    submitLabel?: string;
    /**
     * Shown beside the fields, held in view while they scroll, on a wider
     * panel: a package's card preview (D136). Under the fields on a phone.
     */
    aside?: ReactNode;
    'data-test'?: string;
    description?: string;
    dirty: boolean;
    processing: boolean;
    errors: Partial<Record<string, string>>;
    onSubmit: () => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const body = useRef<HTMLDivElement>(null);
    const marked = Object.keys(errors).filter((key) => errors[key]);
    const markedKey = marked.join('|');

    useEffect(() => {
        if (markedKey === '') {
            return;
        }

        const field = body.current?.querySelector<HTMLElement>(
            '[aria-invalid="true"]',
        );

        if (field) {
            field.scrollIntoView({ block: 'center', behavior: 'smooth' });
            field.focus({ preventScroll: true });
        } else {
            body.current?.scrollTo({ top: 0, behavior: 'smooth' });
        }
    }, [markedKey]);

    const requestClose = async () => {
        if (processing) {
            return;
        }

        if (
            dirty &&
            !(await confirm({
                title: t('common.coupon_form.discard_title'),
                description: t('common.coupon_form.discard_body'),
                confirmLabel: t('common.coupon_form.discard'),
            }))
        ) {
            return;
        }

        onClose();
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (!processing) {
            onSubmit();
        }
    };

    return (
        <Sheet open={open} onOpenChange={(next) => !next && requestClose()}>
            <SheetContent
                side="right"
                data-full-phone=""
                data-test={dataTest}
                // With no line under the title, nothing describes the panel.
                {...(description ? {} : { 'aria-describedby': undefined })}
                className={cn(
                    'w-full gap-0 sm:max-w-2xl',
                    aside !== undefined && 'lg:max-w-5xl',
                )}
                // A new coupon starts in its code; a coupon being changed
                // opens on the panel itself, its code not selected.
                onOpenAutoFocus={(event) => {
                    if (editing) {
                        event.preventDefault();
                        body.current?.focus({ preventScroll: true });
                    }
                }}
            >
                <form
                    onSubmit={submit}
                    noValidate
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <SheetHeader className="border-border border-b px-4 py-4 pr-12 sm:px-6">
                        <SheetTitle className="text-lg">
                            {title ??
                                t(
                                    editing
                                        ? 'common.coupon_form.edit_title'
                                        : 'common.coupon_form.create_title',
                                )}
                        </SheetTitle>
                        {description && (
                            <SheetDescription>{description}</SheetDescription>
                        )}
                    </SheetHeader>

                    <div
                        ref={body}
                        tabIndex={-1}
                        className="@container min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-5 outline-none sm:px-6"
                    >
                        {marked.length > 0 && (
                            <Notice
                                tone="danger"
                                inset
                                className="mb-5"
                                data-test="coupon-form-errors"
                            >
                                {t('common.coupon_form.errors')}
                            </Notice>
                        )}
                        {aside === undefined ? (
                            <div className="divide-border space-y-6 divide-y [&>*:not(:last-child)]:pb-6">
                                {children}
                            </div>
                        ) : (
                            <div className="grid items-start gap-6 @min-[52rem]:grid-cols-[minmax(0,1fr)_19rem] @min-[52rem]:gap-8">
                                <div className="divide-border min-w-0 space-y-6 divide-y [&>*:not(:last-child)]:pb-6">
                                    {children}
                                </div>
                                <aside className="min-w-0 @min-[52rem]:sticky @min-[52rem]:top-0">
                                    {aside}
                                </aside>
                            </div>
                        )}
                    </div>

                    <SheetFooter className="border-border flex-row justify-end gap-2 border-t px-4 py-3 sm:px-6">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => void requestClose()}
                            disabled={processing}
                        >
                            {t('common.coupon_form.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={processing}
                            aria-busy={processing || undefined}
                            data-test="coupon-submit"
                        >
                            {processing && <Spinner />}
                            {submitLabel ??
                                t(
                                    editing
                                        ? 'common.coupon_form.save'
                                        : 'common.coupon_form.create',
                                )}
                        </Button>
                    </SheetFooter>
                </form>
            </SheetContent>
        </Sheet>
    );
}

/**
 * One group of a coupon's fields under its heading, two to a line where the
 * panel has room. `optional` marks a group nothing in it has to be filled.
 */
export function CouponFormSection({
    title,
    optional = false,
    children,
    className,
}: {
    title: string;
    optional?: boolean;
    children: ReactNode;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <section className="min-w-0">
            <div className="mb-4 flex items-center gap-2">
                <h3 className="text-foreground text-base font-semibold">
                    {title}
                </h3>
                {optional && (
                    <StatusPill
                        tone="neutral"
                        label={t('common.coupon_form.optional')}
                    />
                )}
            </div>
            <div
                className={cn(
                    'grid grid-cols-1 items-start gap-4 @min-[30rem]:grid-cols-2',
                    className,
                )}
            >
                {children}
            </div>
        </section>
    );
}

/** A labelled box to type in, with the unit it is in shown inside it. */
export function CouponTextField({
    label,
    error,
    required,
    unit,
    onValue,
    className,
    fieldClassName,
    ...input
}: Omit<ComponentProps<typeof Input>, 'onChange'> & {
    label: string;
    error?: string;
    unit?: '%' | '৳';
    /** What it says while empty: an example, or what empty means. */
    placeholder: string;
    onValue: (value: string) => void;
    /** For the field as a whole, e.g. to take the whole line. */
    fieldClassName?: string;
}) {
    return (
        <FormField
            label={label}
            error={error}
            required={required}
            className={cn('min-w-0', fieldClassName)}
        >
            {(props) => (
                <div className="relative min-w-0">
                    {unit && (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'text-muted-foreground pointer-events-none absolute inset-y-0 flex items-center text-sm',
                                unit === '%' ? 'right-3' : 'left-3',
                            )}
                        >
                            {unit}
                        </span>
                    )}
                    <Input
                        {...props}
                        {...input}
                        className={cn(
                            unit === '%' && 'pr-8',
                            unit === '৳' && 'pl-7',
                            className,
                        )}
                        onChange={(event) => onValue(event.target.value)}
                    />
                </div>
            )}
        </FormField>
    );
}

/** A yes-or-no setting, laid out as tall as a field beside it. */
export function CouponSwitchRow({
    label,
    checked,
    onChange,
    className,
    'data-test': dataTest,
}: {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    className?: string;
    'data-test'?: string;
}) {
    return (
        <div
            className={cn(
                'flex min-h-9 items-center justify-between gap-3 self-end rounded-lg border px-3 py-2 text-sm',
                className,
            )}
            data-test={dataTest}
        >
            <span>{label}</span>
            <ToggleSwitch
                checked={checked}
                label={label}
                onCheckedChange={onChange}
            />
        </div>
    );
}
