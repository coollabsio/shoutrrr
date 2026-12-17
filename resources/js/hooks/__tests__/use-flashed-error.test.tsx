import type * as InertiaReact from '@inertiajs/react';
import { act, renderHook } from '@testing-library/react';
import { expect, it, vi } from 'vitest';

import { useFlashedError } from '@/hooks/use-flashed-error';

const flash = vi.hoisted((): { current: object } => ({ current: {} }));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof InertiaReact>()),
    usePage: () => ({ props: { flash: flash.current } }),
}));

function start(first: object) {
    flash.current = first;
    const { result, rerender } = renderHook(() => useFlashedError());

    return {
        error: () => result.current[0],
        dismiss: () => act(() => result.current[1]()),
        receive: (next: object) => {
            flash.current = next;
            rerender();
        },
    };
}

const none = { success: null, error: null };
const denied = { success: null, error: 'Access denied.' };

it('keeps an error after a background refresh has cleared the flash', () => {
    const page = start(denied);

    page.receive({ ...none });
    expect(page.error()).toBe('Access denied.');

    page.dismiss();
    expect(page.error()).toBeNull();
});

it('shows the same error again after it was dismissed', () => {
    const page = start(denied);
    page.dismiss();
    page.receive({ ...none });

    page.receive({ ...denied });

    expect(page.error()).toBe('Access denied.');
});

it('drops an error once something else has worked', () => {
    const page = start(denied);
    page.receive({ ...none });

    page.receive({ success: 'Account connected.', error: null });

    expect(page.error()).toBeNull();
});
