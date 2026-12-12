import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';

export type AccountSummaryItem = {
    key: string;
    label: string;
    value: ReactNode;
    hint?: string;
    icon: LucideIcon;
    tone?: StatCardTone;
};

/**
 * The row of figures at the top of a partner's or vendor's admin page — the
 * same shape on both, so the two pages read alike at a glance.
 */
export default function AccountSummary({
    items,
}: {
    items: AccountSummaryItem[];
}) {
    return (
        <StatCardGrid>
            {items.map((item) => (
                <StatCard
                    key={item.key}
                    size="compact"
                    label={item.label}
                    value={item.value}
                    hint={item.hint}
                    icon={item.icon}
                    tone={item.tone ?? 'neutral'}
                />
            ))}
        </StatCardGrid>
    );
}
