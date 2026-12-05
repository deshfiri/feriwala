import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type ZoneCode = 'inside_dhaka' | 'sub_dhaka' | 'outside_dhaka';

export type Names = { en: string; bn: string };

export type DistrictRow = {
    id: number;
    name: Names;
    aliases: string[];
    zone: ZoneCode;
    /** How many areas it has, and how many are in a zone unlike its own. */
    areas: number;
    apart: number;
};

export type Zones = {
    codes: ZoneCode[];
    /** How many areas are in each zone. */
    areas: Record<ZoneCode, number>;
    districts: DistrictRow[];
    /** How many areas each check found. */
    issues: Record<string, number>;
};

/** Each zone's colour, wherever a zone is shown. */
export const ZONE_DOTS = {
    inside_dhaka: 'bg-success',
    sub_dhaka: 'bg-warning',
    outside_dhaka: 'bg-info',
} as const;

export function ZonePill({ zone }: { zone: ZoneCode }) {
    const { t } = useTranslation();

    return (
        <Badge variant="outline" className="gap-1.5 font-medium">
            <span
                className={cn('size-2 rounded-full', ZONE_DOTS[zone])}
                aria-hidden="true"
            />
            {t(`status.delivery_area.${zone}`)}
        </Badge>
    );
}
