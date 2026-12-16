import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import { Checkbox } from '@/components/ui/checkbox';
import { useTranslation } from '@/hooks/use-translation';

/** What a courier still has of an order staff are about to cancel (ParcelBeforeCancelling). */
export type CancelParcel = {
    live: boolean;
    unsure: boolean;
    courier: string | null;
    tracking: string | null;
    status: string | null;
    /** Banij asks this courier itself when the order is cancelled. */
    asks: boolean;
    /** Units were already taken for it, so where they are now matters. */
    goods: boolean;
};

export type CancelParcelAnswers = {
    parcel_cancelled: boolean;
    goods_with_courier: boolean;
};

export const noParcelAnswers: CancelParcelAnswers = {
    parcel_cancelled: false,
    goods_with_courier: false,
};

/**
 * First the parcel, then the order: what staff are told, and asked, about the
 * parcel in every window that cancels an order.
 */
export default function CancelParcelFields({
    parcel,
    answers,
    onChange,
    error,
}: {
    parcel: CancelParcel | null | undefined;
    answers: CancelParcelAnswers;
    onChange: (answers: CancelParcelAnswers) => void;
    error?: string;
}) {
    const { t } = useTranslation();

    if (!parcel) {
        return null;
    }

    const courier = parcel.courier ?? '';
    const waiting = parcel.live || parcel.unsure;

    return (
        <div className="space-y-4" data-test="cancel-parcel">
            {waiting && (
                <>
                    <Notice
                        tone="warning"
                        title={t('orders.admin.cancel_parcel.title')}
                    >
                        {parcel.unsure
                            ? t('orders.admin.cancel_parcel.unsure')
                            : t(
                                  parcel.tracking
                                      ? 'orders.admin.cancel_parcel.live'
                                      : 'orders.admin.cancel_parcel.live_no_tracking',
                                  {
                                      courier,
                                      tracking: parcel.tracking ?? '',
                                  },
                              )}
                        {parcel.asks &&
                            ` ${t('orders.admin.cancel_parcel.asks', { courier })}`}
                    </Notice>
                    <Answer
                        id="parcel-cancelled"
                        checked={answers.parcel_cancelled}
                        onChange={(parcel_cancelled) =>
                            onChange({ ...answers, parcel_cancelled })
                        }
                        label={
                            parcel.unsure
                                ? t('orders.admin.cancel_parcel.confirm_unsure')
                                : t('orders.admin.cancel_parcel.confirm', {
                                      courier,
                                  })
                        }
                        help={
                            parcel.asks
                                ? t('orders.admin.cancel_parcel.confirm_asks', {
                                      courier,
                                  })
                                : undefined
                        }
                    />
                </>
            )}
            {parcel.goods && (
                <Answer
                    id="goods-with-courier"
                    checked={answers.goods_with_courier}
                    onChange={(goods_with_courier) =>
                        onChange({ ...answers, goods_with_courier })
                    }
                    label={t('orders.admin.cancel_parcel.goods')}
                    help={t('orders.admin.cancel_parcel.goods_help')}
                />
            )}
            <InputError message={error} />
        </div>
    );
}

function Answer({
    id,
    checked,
    onChange,
    label,
    help,
}: {
    id: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
    help?: string;
}) {
    return (
        <div className="flex items-start gap-2.5">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(next) => onChange(next === true)}
                aria-describedby={help ? `${id}-help` : undefined}
                className="mt-0.5"
                data-test={id}
            />
            <div className="grid gap-0.5">
                <label
                    htmlFor={id}
                    className="cursor-pointer text-sm leading-snug font-medium"
                >
                    {label}
                </label>
                {help && (
                    <p
                        id={`${id}-help`}
                        className="text-muted-foreground text-xs"
                    >
                        {help}
                    </p>
                )}
            </div>
        </div>
    );
}
