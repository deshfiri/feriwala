import { useState } from 'react';
import NativeSelect from '@/components/forms/native-select';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { ZoneCode } from './zones';

/** "12 chosen — move to [zone]": one change for everything that is ticked. */
export default function ZoneMoveBar({
    label,
    codes,
    withDistrict = false,
    processing,
    onMove,
    onClear,
    children,
}: {
    label: string;
    codes: ZoneCode[];
    /** Also offers going back to the district's zone. */
    withDistrict?: boolean;
    processing: boolean;
    onMove: (zone: string) => void;
    onClear: () => void;
    children?: React.ReactNode;
}) {
    const { t } = useTranslation();
    const [zone, setZone] = useState('');

    return (
        <div className="bg-surface-subtle flex flex-wrap items-center gap-2 border-y px-4 py-2.5 text-sm sm:px-5">
            <span className="font-medium">{label}</span>
            {children}
            <div className="ms-auto flex flex-wrap items-center gap-2">
                <NativeSelect
                    value={zone}
                    onChange={(event) => setZone(event.target.value)}
                    aria-label={t('delivery_zones.move_to')}
                    className="w-auto"
                >
                    <option value="">{t('delivery_zones.move_to')}</option>
                    {codes.map((code) => (
                        <option key={code} value={code}>
                            {t(`status.delivery_area.${code}`)}
                        </option>
                    ))}
                    {withDistrict && (
                        <option value="district">
                            {t('delivery_zones.same_as_district')}
                        </option>
                    )}
                </NativeSelect>
                <Button
                    type="button"
                    size="sm"
                    disabled={zone === '' || processing}
                    onClick={() => onMove(zone)}
                >
                    {t('delivery_zones.move')}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={onClear}
                >
                    {t('common.actions.cancel')}
                </Button>
            </div>
        </div>
    );
}
