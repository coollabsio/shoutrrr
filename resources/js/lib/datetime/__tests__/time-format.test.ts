import { describe, expect, it } from 'vitest';

import { dayjs } from '../dayjs';
import { formatClock, timePattern, to12h, to24h } from '../time-format';

describe('formatClock', () => {
    it('formats 12-hour times with padded minutes', () => {
        expect(formatClock(9, 0, '12h')).toBe('9:00 AM');
        expect(formatClock(9, 37, '12h')).toBe('9:37 AM');
        expect(formatClock(0, 5, '12h')).toBe('12:05 AM');
        expect(formatClock(12, 0, '12h')).toBe('12:00 PM');
        expect(formatClock(17, 30, '12h')).toBe('5:30 PM');
    });

    it('formats 24-hour times with padded hours and minutes', () => {
        expect(formatClock(0, 5, '24h')).toBe('00:05');
        expect(formatClock(9, 0, '24h')).toBe('09:00');
        expect(formatClock(12, 0, '24h')).toBe('12:00');
        expect(formatClock(23, 59, '24h')).toBe('23:59');
    });
});

describe('timePattern', () => {
    it('renders a dayjs instant in each clock style', () => {
        const d = dayjs.utc('2026-06-16T17:05:00Z');
        expect(d.format(timePattern('12h'))).toBe('5:05 PM');
        expect(d.format(timePattern('24h'))).toBe('17:05');
    });
});

describe('to12h / to24h', () => {
    it('round-trips every hour of the day', () => {
        for (let hour = 0; hour < 24; hour += 1) {
            const { hour12, meridiem } = to12h(hour);
            expect(hour12).toBeGreaterThanOrEqual(1);
            expect(hour12).toBeLessThanOrEqual(12);
            expect(to24h(hour12, meridiem)).toBe(hour);
        }
    });

    it('maps midnight and noon to 12', () => {
        expect(to12h(0)).toEqual({ hour12: 12, meridiem: 'AM' });
        expect(to12h(12)).toEqual({ hour12: 12, meridiem: 'PM' });
    });
});
