/**
 * Calendar days as `YYYY-MM-DD` strings, free of any clock or time zone: read
 * and written at midnight UTC, so no device can move one to the day before.
 */
export const day = (value: string) => new Date(`${value}T00:00:00Z`);
export const key = (date: Date) => date.toISOString().slice(0, 10);
export const monthOf = (value: string) => value.slice(0, 7);

export const shiftMonth = (month: string, by: number) => {
    const date = day(`${month}-01`);
    date.setUTCMonth(date.getUTCMonth() + by);

    return monthOf(key(date));
};

export const shiftDay = (value: string, by: number) => {
    const date = day(value);
    date.setUTCDate(date.getUTCDate() + by);

    return key(date);
};

const two = (value: number) => String(value).padStart(2, '0');

/** This moment on the device's own clock, as a date box holds it. */
export const now = () => {
    const at = new Date();

    return `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}T${two(at.getHours())}:${two(at.getMinutes())}`;
};

/** `18:05` as the hour, minute and half of the day a person says. */
export const clock = (time: string) => {
    const hour = Number(time.slice(0, 2));

    return {
        hour: hour % 12 || 12,
        minute: time.slice(3, 5),
        half: hour < 12 ? ('am' as const) : ('pm' as const),
    };
};

export const timeOf = ({ hour, minute, half }: ReturnType<typeof clock>) =>
    `${two((hour % 12) + (half === 'pm' ? 12 : 0))}:${minute}`;
