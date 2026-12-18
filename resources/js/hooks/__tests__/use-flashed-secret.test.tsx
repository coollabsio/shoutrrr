import { createInertiaApp, router } from '@inertiajs/react';
import { render, screen, waitFor } from '@testing-library/react';
import { expect, it } from 'vitest';

import { useFlashedSecret } from '@/hooks/use-flashed-secret';

function Page() {
    return <p>Secret: {useFlashedSecret('webhookSecret') ?? 'none'}</p>;
}

const page = (webhookSecret: string | null) => ({
    component: 'settings/workspace/webhooks',
    props: { errors: {}, flash: { success: 'Webhook added.', webhookSecret } },
    url: '/settings/workspace/webhooks',
    version: null,
    flash: {},
    rescuedProps: [],
    rememberedState: {},
});

// Against the real router: what matters is what it leaves in the browser history.
it('shows a flashed secret while the page is open, and keeps it out of the history', async () => {
    document.body.innerHTML = '<div id="app"></div>';

    await createInertiaApp({
        page: page('whsec_first') as never,
        resolve: () => Page,
        setup: ({ App, props }) => {
            render(<App {...props} />);
        },
    });

    const historyState = () => JSON.stringify(window.history.state);
    const isScrubbed = () => {
        expect(historyState()).toContain('"success":"Webhook added."');
        expect(historyState()).toContain('"webhookSecret":null');
        expect(historyState()).not.toContain('whsec_');
    };

    await waitFor(isScrubbed);
    expect(screen.getByText('Secret: whsec_first')).toBeInTheDocument();

    // Rotating right after shows the new one.
    router.replaceProp('flash.webhookSecret', 'whsec_second');
    expect(await screen.findByText('Secret: whsec_second')).toBeInTheDocument();
    await waitFor(isScrubbed);
    expect(screen.getByText('Secret: whsec_second')).toBeInTheDocument();
});
