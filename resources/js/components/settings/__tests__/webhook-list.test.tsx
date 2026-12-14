import type * as InertiaReact from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import WebhookList from '@/components/settings/webhook-list';
import type { Webhook } from '@/types/webhooks';

const confirm = vi.hoisted(() => vi.fn());
const router = vi.hoisted(() => ({
    post: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
}));

vi.mock('@/components/common/confirm-dialog', () => ({
    useConfirm: () => confirm,
}));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof InertiaReact>()),
    router,
}));

const webhook = (overrides: Partial<Webhook> = {}): Webhook => ({
    id: 'w1',
    name: 'n8n automations',
    url: 'https://n8n.example.com/hook/1',
    events: ['post.published', 'post.failed'],
    enabled: true,
    status: 'working',
    disabled_reason: null,
    disabled_at: null,
    failing_since: null,
    last_delivered_at: '2026-12-14T11:58:00Z',
    created_by: { name: 'Sam', is_member: true },
    created_at: '2026-12-01T10:00:00Z',
    ...overrides,
});

const off = (overrides: Partial<Webhook> = {}): Webhook =>
    webhook({
        enabled: false,
        status: 'off',
        disabled_reason: 'manual',
        disabled_at: '2026-12-14T10:00:00Z',
        ...overrides,
    });

function show(webhooks: Webhook[], limit = 10) {
    render(
        <WebhookList
            webhooks={webhooks}
            events={[]}
            limit={limit}
            selectedWebhookId={null}
        />,
    );
}

async function openMenu(name: string) {
    fireEvent.click(
        screen.getByRole('button', { name: `Actions for ${name}` }),
    );

    return screen.findByRole('menu');
}

beforeEach(() => {
    vi.useFakeTimers({
        toFake: ['Date'],
        now: new Date('2026-12-14T12:00:00Z'),
    });
});

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
});

describe('WebhookList', () => {
    it('describes a working webhook', () => {
        show([webhook()]);

        const row = screen.getByRole('listitem');
        expect(row).toHaveTextContent('Working');
        expect(row).toHaveTextContent('https://n8n.example.com/hook/1');
        // A tooltip could never show under the link that covers the row.
        expect(row.querySelector('[title]')).toBeNull();
        expect(row).toHaveTextContent(
            '2 events · added by Sam · last delivered 2 minutes ago',
        );
        expect(row).not.toHaveTextContent('no longer a member');
    });

    it('says so when nothing was delivered and only one event is chosen', () => {
        show([
            webhook({
                events: ['post.failed'],
                last_delivered_at: null,
                created_by: null,
            }),
        ]);

        expect(screen.getByRole('listitem')).toHaveTextContent(
            '1 event · nothing delivered yet',
        );
        expect(screen.queryByText(/added by/)).toBeNull();
    });

    it('marks a failing webhook', () => {
        show([
            webhook({
                status: 'failing',
                failing_since: '2026-12-12T12:00:00Z',
            }),
        ]);

        expect(screen.getByText('Failing')).toBeInTheDocument();
        expect(screen.queryByText(/Failing for/)).toBeNull();
    });

    it.each([
        [
            'failing',
            // Counts to the moment it was turned off, not to today.
            off({
                disabled_reason: 'failing',
                failing_since: '2026-12-03T10:00:00Z',
                disabled_at: '2026-12-08T11:00:00Z',
            }),
            'Failing for 5 days',
        ],
        [
            'failing, with the streak forgotten after a new URL',
            off({ disabled_reason: 'failing', failing_since: null }),
            'Turned off after it kept failing',
        ],
        [
            'gone',
            off({ disabled_reason: 'gone' }),
            'The receiver asked us to stop',
        ],
    ])('explains a webhook turned off for %s', (_reason, row, text) => {
        show([row]);

        expect(screen.getByText('Turned off')).toBeInTheDocument();
        expect(screen.getByText(text)).toBeInTheDocument();
    });

    it('explains nothing when someone turned it off by hand', () => {
        show([off({ failing_since: '2026-12-01T10:00:00Z' })]);

        expect(screen.getByText('Turned off')).toBeInTheDocument();
        expect(
            screen.queryByText(/Failing for|kept failing|asked us to stop/),
        ).toBeNull();
    });

    it('flags a person who has left', () => {
        show([webhook({ created_by: { name: 'Alex', is_member: false } })]);

        expect(screen.getByRole('listitem')).toHaveTextContent(
            'added by Alex (no longer a member)',
        );
    });

    it('invites you to add the first one', () => {
        show([]);

        expect(screen.getByText('No webhooks yet')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Add webhook' }));
        expect(screen.getByRole('dialog')).toHaveTextContent('Add a webhook');
    });

    it('stops at the limit and says why', () => {
        show([webhook(), webhook({ id: 'w2', name: 'CRM sync' })], 2);

        expect(
            screen.getByRole('button', { name: 'Add webhook' }),
        ).toBeDisabled();
        expect(
            screen.getByText('You have all 2 webhooks a workspace can have.', {
                exact: false,
            }),
        ).toBeInTheDocument();
    });

    it('turns a webhook off and on from its menu, without asking', async () => {
        show([webhook(), off({ id: 'w2', name: 'CRM sync' })]);

        const working = await openMenu('n8n automations');
        fireEvent.click(
            within(working).getByRole('menuitem', { name: 'Turn off' }),
        );
        expect(router.patch).toHaveBeenLastCalledWith(
            '/settings/workspace/webhooks/w1',
            { enabled: false },
            expect.anything(),
        );

        const turnedOff = await openMenu('CRM sync');
        fireEvent.click(
            within(turnedOff).getByRole('menuitem', { name: 'Turn on' }),
        );
        expect(router.patch).toHaveBeenLastCalledWith(
            '/settings/workspace/webhooks/w2',
            { enabled: true },
            expect.anything(),
        );
        expect(confirm).not.toHaveBeenCalled();
    });

    it.each([
        ['Rotate secret', 'The old secret keeps working for 24 hours.', 'post'],
        [
            'Delete',
            'Events stop right away and the delivery log is deleted.',
            'delete',
        ],
    ] as const)('asks before %s', async (item, description, method) => {
        show([webhook()]);

        confirm.mockResolvedValueOnce(false);
        fireEvent.click(
            within(await openMenu('n8n automations')).getByRole('menuitem', {
                name: item,
            }),
        );
        await vi.waitFor(() => expect(confirm).toHaveBeenCalledTimes(1));
        expect(confirm).toHaveBeenLastCalledWith(
            expect.objectContaining({ description }),
        );
        expect(router[method]).not.toHaveBeenCalled();

        confirm.mockResolvedValueOnce(true);
        fireEvent.click(
            within(await openMenu('n8n automations')).getByRole('menuitem', {
                name: item,
            }),
        );
        await vi.waitFor(() => expect(router[method]).toHaveBeenCalledTimes(1));
    });
});
