/** Banij's own time, as the server keeps it (`app.timezone`). */
const BANIJ_TIME = 'Asia/Dhaka';

/**
 * Sets the page server to Bangladesh time (2026-12-28).
 *
 * A page opened afresh is drawn there first, every time on it included, and the
 * live machine's clock runs on UTC. An order placed at 1:17 AM read 7:17 PM of
 * the day before until the page came alive, several seconds on a slow phone.
 * The browser then found another time than the one drawn, and drew the whole
 * page a second time.
 */
export function setPageServerClock(): void {
    // A browser keeps its own clock.
    if (typeof window === 'undefined') {
        process.env.TZ = BANIJ_TIME;
    }
}
