import { act, screen } from '@testing-library/react';

/** Presses Edit (or Add) on every closed settings card. */
export function openCards() {
    act(() => {
        screen
            .getAllByRole('button', { expanded: false })
            .filter((button) =>
                /^common\.actions\.(edit|add): /.test(
                    button.getAttribute('aria-label') ?? '',
                ),
            )
            .forEach((button) => button.click());
    });
}
