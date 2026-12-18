import type * as InertiaReact from '@inertiajs/react';
import { render } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vitest';

import { FlashListener } from '@/components/common/flash-listener';

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
const flash = vi.hoisted((): { current: object } => ({ current: {} }));

vi.mock('sonner', () => ({ toast }));
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof InertiaReact>()),
    usePage: () => ({ props: { flash: flash.current } }),
}));

beforeEach(() => {
    vi.clearAllMocks();
});

/** One answer from the server after another. */
function receive(...answers: object[]) {
    const view = render(<FlashListener />);

    for (const answer of answers) {
        // Every answer is a new object, also when nothing in it changed.
        flash.current = { success: null, error: null, ...answer };
        view.rerender(<FlashListener />);
    }
}

// The server sends a message once, to whichever request comes first.
it('shows a message once, whether the visit or a background refresh brought it', () => {
    receive({ success: 'Saved.' }, {}, {});

    expect(toast.success).toHaveBeenCalledExactlyOnceWith('Saved.');

    vi.clearAllMocks();
    receive({}, { error: 'Not sent.' }, {});

    expect(toast.error).toHaveBeenCalledExactlyOnceWith('Not sent.');
});

it('does not repeat a message that two requests were given', () => {
    receive({ success: 'Saved.' }, { success: 'Saved.' }, {});

    expect(toast.success).toHaveBeenCalledOnce();
});

it('shows the same message again for the next action', () => {
    receive({ success: 'Saved.' }, {}, { success: 'Saved.' });

    expect(toast.success).toHaveBeenCalledTimes(2);
});
