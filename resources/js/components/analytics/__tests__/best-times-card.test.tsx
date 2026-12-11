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
});
