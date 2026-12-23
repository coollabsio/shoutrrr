export type TimeFormat = '12h' | '24h';

/** dayjs pattern for a clock time, e.g. "2:30 PM" or "14:30". */
export function timePattern(format: TimeFormat): string {
    return format === '24h' ? 'HH:mm' : 'h:mm A';
}

/** Clock label for a wall-clock hour/minute pair. */
export function formatClock(
    hour: number,
    minute: number,
    format: TimeFormat,
): string {
    const mm = String(minute).padStart(2, '0');
    if (format === '24h') {
        return `${String(hour).padStart(2, '0')}:${mm}`;
    }
    const hour12 = hour % 12 === 0 ? 12 : hour % 12;

    return `${hour12}:${mm} ${hour < 12 ? 'AM' : 'PM'}`;
}

/** 12-hour clock parts of a 0-23 hour. */
export function to12h(hour: number): { hour12: number; meridiem: 'AM' | 'PM' } {
    return {
        hour12: hour % 12 === 0 ? 12 : hour % 12,
        meridiem: hour < 12 ? 'AM' : 'PM',
    };
}

/** 0-23 hour from 12-hour clock parts. */
export function to24h(hour12: number, meridiem: 'AM' | 'PM'): number {
    return (hour12 % 12) + (meridiem === 'PM' ? 12 : 0);
}

/** Hour options for a picker: 1-12 for the 12-hour clock, 0-23 for the 24-hour clock. */
export const HOUR_ITEMS: Record<
    TimeFormat,
    { value: string; label: string }[]
> = {
    '12h': Array.from({ length: 12 }, (_, i) => i + 1).map((h) => ({
        value: String(h),
        label: String(h).padStart(2, '0'),
    })),
    '24h': Array.from({ length: 24 }, (_, h) => ({
        value: String(h),
        label: String(h).padStart(2, '0'),
    })),
};
