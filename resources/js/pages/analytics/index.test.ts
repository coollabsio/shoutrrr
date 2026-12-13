import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { describe, expect, it } from 'vitest';

import { disabledPlatformLabels } from '@/lib/platforms';

const source = readFileSync(resolve(import.meta.dirname, 'index.tsx'), 'utf8');

describe('analytics disabled metric notices', () => {
    it('shows partial platform disables where metrics are used', () => {
        expect(source).toContain('{!metricsDisabled && (');
        expect(source).toContain('AnalyticsPollingBanner');
        expect(source).toContain('Some analytics are temporarily disabled');
        expect(source).toContain(
            'Some account metrics are temporarily disabled',
        );
        expect(source).toContain('Some post metrics are temporarily disabled');
    });

    it('derives disabled platform labels from the polling payload keys', () => {
        // The notices are built via disabledPlatformLabels, which derives the
        // set from the payload keys instead of a hardcoded platform list.
        expect(source).not.toContain(
            "const analyticsPlatforms: PlatformName[] = ['x', 'bluesky', 'linkedin'];",
        );
        expect(source).toContain('disabledPlatformLabels');

        expect(
            disabledPlatformLabels({
                x: true,
                bluesky: false,
                linkedin: false,
                facebook: true,
                instagram: true,
                threads: true,
                discord: true,
            }),
        ).toEqual(['Bluesky', 'LinkedIn']);
        expect(
            disabledPlatformLabels({
                x: true,
                bluesky: true,
                linkedin: true,
                facebook: true,
                instagram: true,
                threads: true,
                discord: true,
            }),
        ).toEqual([]);
    });
});

describe('analytics post comparison links', () => {
    it('links comparison rows to the post detail route', () => {
        expect(source).toContain(
            "import { show as postRoute } from '@/routes/posts';",
        );
        expect(source).toContain('href={postRoute(row.id).url}');
    });
});

describe('analytics headline summary', () => {
    it('renders stat tiles for followers, engagement, and posts', () => {
        expect(source).toContain('StatTile');
        expect(source).toContain('metric={summary.followers}');
        expect(source).toContain('metric={summary.engagement}');
        expect(source).toContain('metric={summary.posts}');
    });

    it('renders a per-account follower growth chart with post markers', () => {
        expect(source).toContain('FollowerChart');
        expect(source).toContain('accountMetricsEnabled={');
        expect(source).toContain('posts={posts}');
    });
});

describe('analytics range switching', () => {
    it('reloads only the range-dependent props and preserves scroll/state', () => {
        expect(source).toContain('preserveScroll');
        expect(source).toContain('preserveState');
        expect(source).toContain('only={RANGE_RELOAD_PROPS}');
    });
});

describe('accounts without follower counts', () => {
    it('says so instead of promising a later sync', () => {
        expect(source).toContain("a.status === 'unsupported'");
        expect(
            readFileSync(
                resolve(
                    import.meta.dirname,
                    '../../components/analytics/follower-chart.tsx',
                ),
                'utf8',
            ),
        ).toContain('Follower counts aren’t available for this account.');
    });
});
