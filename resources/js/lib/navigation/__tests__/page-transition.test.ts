import { describe, expect, it } from 'vitest';

import {
    PAGE_ENTER_OFFSET_PX,
    pageEnterKeyframes,
    shouldAnimatePageTransition,
    transitionScope,
} from '../page-transition';

describe('transitionScope', () => {
    it('groups pages by persistent settings layout', () => {
        expect(transitionScope('settings/profile')).toBe('settings');
        expect(transitionScope('settings/workspace/members')).toBe(
            'workspace-settings',
        );
        expect(transitionScope('settings/instance-polling')).toBe(
            'instance-settings',
        );
        expect(transitionScope('posts/index')).toBeNull();
    });
});

describe('shouldAnimatePageTransition', () => {
    it('does not animate the first render or a same-page visit', () => {
        expect(
            shouldAnimatePageTransition({
                previous: null,
                next: 'posts/index',
            }),
        ).toBe(false);
        expect(
            shouldAnimatePageTransition({
                previous: 'posts/index',
                next: 'posts/index',
            }),
        ).toBe(false);
    });

    it('animates the whole content when moving between pages', () => {
        expect(
            shouldAnimatePageTransition({
                previous: 'posts/index',
                next: 'calendar/index',
            }),
        ).toBe(true);
        expect(
            shouldAnimatePageTransition({
                previous: 'posts/index',
                next: 'settings/profile',
            }),
        ).toBe(true);
    });

    it('leaves the shared settings chrome alone inside one layout group', () => {
        const move = {
            previous: 'settings/profile',
            next: 'settings/security',
        };

        expect(shouldAnimatePageTransition(move)).toBe(false);
        expect(
            shouldAnimatePageTransition({ ...move, scope: 'settings' }),
        ).toBe(true);
    });

    it('does not animate an inner pane that was just mounted by another group', () => {
        expect(
            shouldAnimatePageTransition({
                previous: 'posts/index',
                next: 'settings/profile',
                scope: 'settings',
            }),
        ).toBe(false);
        expect(
            shouldAnimatePageTransition({
                previous: 'settings/profile',
                next: 'settings/workspace/members',
                scope: 'settings',
            }),
        ).toBe(false);
    });
});

describe('pageEnterKeyframes', () => {
    it('fades and settles from above, never downward', () => {
        const [from, to] = pageEnterKeyframes(false);

        expect(from).toMatchObject({ opacity: 0 });
        expect(String(from.transform)).toMatch(/translateY\(-\d/);
        expect(to).toMatchObject({ opacity: 1, transform: 'translateY(0)' });
        expect(PAGE_ENTER_OFFSET_PX).toBeLessThan(0);
    });

    it('drops the movement under reduced motion and keeps the fade', () => {
        expect(pageEnterKeyframes(true)).toEqual([
            { opacity: 0 },
            { opacity: 1 },
        ]);
    });
});
