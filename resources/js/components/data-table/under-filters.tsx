import { createContext, useContext, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useCardMode } from './use-card-mode';

/** Where a list draws what one of its filter buttons opens. */
export const UnderFiltersPlace = createContext<HTMLElement | null>(null);

/**
 * What a filter button opens, on a full line of its own under the search and
 * the filters. It is drawn outside their line, so opening it never sends the
 * filters beside the search to the next one. A phone's filter sheet shows it
 * where it stands, among the others.
 */
export default function UnderFilters({ children }: { children: ReactNode }) {
    const place = useContext(UnderFiltersPlace);
    const cards = useCardMode();

    return cards === true || place === null
        ? children
        : createPortal(children, place);
}
