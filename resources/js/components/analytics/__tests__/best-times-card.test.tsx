import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { BestTimesCard } from '../best-times-card';

const base = {
    timezone: 'Europe/Berlin',
    days: 90,
    enough_data: true,
    sample_size: 12,
    min_posts_per_slot: 3,
    min_sample: 10,
    top: [{ weekday: 2, hour: 9, score: 1.8, posts: 4 }],
    grid: [{ weekday: 2, hour: 9, score: 1.8, posts: 4 }],
};

describe('BestTimesCard', () => {
    it('renders the top slots in the workspace timezone', () => {
        const { container } = render(<BestTimesCard bestTimes={base} />);

        expect(container.textContent).toContain('Tue');
        expect(container.textContent).toContain('09:00');
        expect(container.textContent).toContain('Europe/Berlin');
    });

    it('explains when there is not enough data', () => {
        const { container } = render(
            <BestTimesCard
                bestTimes={{
                    ...base,
                    enough_data: false,
                    sample_size: 4,
                    top: [],
                    grid: [],
                }}
            />,
        );

        expect(container.textContent).toContain(
            'Not enough published posts with metrics yet — 4 of 10',
        );
    });

    it('lays the grid out as one row per weekday, hours left to right', () => {
        const grid = Array.from({ length: 168 }, (_, index) => ({
            weekday: Math.floor(index / 24) + 1,
            hour: index % 24,
            score: null,
            posts: 0,
        }));
        const { getByRole } = render(
            <BestTimesCard bestTimes={{ ...base, grid }} />,
        );

        const heat = getByRole('img');
        const cells = Array.from(heat.children);

        expect(heat.className).toContain('grid-cols-24');
        expect(heat.className).not.toContain('grid-flow-col');
        expect(cells).toHaveLength(168);
        cells.forEach((cell, index) => {
            const weekday = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][
                Math.floor(index / 24)
            ];
            const hour = String(index % 24).padStart(2, '0');

            expect(cell.getAttribute('title')).toBe(`${weekday} ${hour}:00`);
        });
    });

    it('says so when no hour has enough posts to rank', () => {
        const { container } = render(
            <BestTimesCard bestTimes={{ ...base, top: [] }} />,
        );

        expect(container.textContent).toContain(
            'No hour has enough posts yet to rank.',
        );
    });
});
