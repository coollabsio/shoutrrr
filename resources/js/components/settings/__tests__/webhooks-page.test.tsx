import { HttpCancelledError } from '@inertiajs/core';
import { createInertiaApp, router } from '@inertiajs/react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { ConfirmProvider } from '@/components/common/confirm-dialog';
import { useLivePropsPoll } from '@/hooks/use-live-props';
import WebhooksPage from '@/pages/settings/workspace/webhooks';
import type { Webhook, WebhookDelivery } from '@/types/webhooks';

/**
 * The page on the real router, against a server that answers when the test says
 * so: what matters here is which answer comes last and what the URL is then.
 */

const PATH = '/settings/workspace/webhooks';
const CHROME = ['notifications'];

const webhook = (id: string, name: string): Webhook => ({
    id,
    name,
    url: `https://${id}.example.com/in`,
    events: ['post.published'],
    enabled: true,
    status: 'working',
    disabled_reason: null,
    disabled_at: null,
    failing_since: null,
    last_delivered_at: null,
    created_by: null,
    created_at: null,
});

const row = (
    id: string,
    event: string,
    overrides: Partial<WebhookDelivery> = {},
): WebhookDelivery => ({
    id,
    webhook_id: 'w1',
    event,
    status: 'failed',
    attempts: 8,
    response_status: 500,
    error: 'Returned HTTP 500.',
    duration_ms: 120,
    next_attempt_at: null,
    delivered_at: null,
    created_at: '2026-12-14T11:00:00Z',
    ...overrides,
});

const webhooks = [webhook('w1', 'First'), webhook('w2', 'Second')];

/** Each webhook's log on the server, by its id. */
let logs: Record<string, WebhookDelivery[]>;

/** What the server would show for a URL, as the controller does. */
function propsFor(url: string): Record<string, unknown> {
    const query = new URL(url, window.location.origin).searchParams;
    const rows = logs[query.get('webhook') ?? ''];
    const opened = rows?.find(({ id }) => id === query.get('delivery'));

    return {
        errors: {},
        flash: { success: null, error: null, webhookSecret: null },
        webhooks,
        events: [
            {
                value: 'post.published',
                label: 'Post published',
                available: true,
                note: null,
            },
            {
                value: 'post.failed',
                label: 'Post failed',
                available: true,
                note: null,
            },
        ],
        limit: 10,
        selectedWebhookId: query.get('webhook'),
        deliveries: rows
            ? {
                  data: rows.filter(
                      ({ status }) =>
                          status === (query.get('status') ?? status),
                  ),
                  next_cursor: null,
                  has_more: false,
              }
            : null,
        delivery: opened
            ? {
                  ...opened,
                  body: { about: opened.id },
                  response_excerpt: 'Server trouble',
              }
            : null,
        notifications: [],
        billing: { plan: 'Free' },
    };
}

type Call = {
    method: string;
    url: string;
    data: unknown;
    only: string[] | null;
    aborted: () => boolean;
    /** Answers with what the server has now, or with the page it redirects to. */
    answer: (options?: {
        url?: string;
        props?: Record<string, unknown>;
        extra?: Record<string, unknown>;
    }) => Promise<void>;
    fail: () => Promise<void>;
};

let calls: Call[];
let now = Date.parse('2026-12-14T12:00:00Z');

type RequestConfig = {
    method: string;
    url: string;
    data?: unknown;
    headers?: Record<string, unknown>;
    signal?: AbortSignal;
};

const client = {
    request: ({ method, url, data, headers, signal }: RequestConfig) =>
        new Promise<{ status: number; data: string; headers: object }>(
            (resolve, reject) => {
                const partial = headers?.['X-Inertia-Partial-Data'];
                const only =
                    typeof partial === 'string' ? partial.split(',') : null;
                const always = ['errors', 'flash'];
                signal?.addEventListener('abort', () =>
                    reject(new HttpCancelledError()),
                );

                calls.push({
                    method,
                    url: url.replace(window.location.origin, ''),
                    data,
                    only,
                    aborted: () => signal?.aborted ?? false,
                    answer: async (options = {}) => {
                        const target = options.url ?? url;
                        const props = { ...propsFor(target), ...options.props };

                        await act(async () => {
                            resolve({
                                status: 200,
                                data: JSON.stringify(
                                    pageObject(
                                        target,
                                        Object.fromEntries(
                                            Object.entries(props).filter(
                                                ([key]) =>
                                                    only === null ||
                                                    only.includes(key) ||
                                                    always.includes(key),
                                            ),
                                        ),
                                        options.extra,
                                    ),
                                ),
                                headers: { 'x-inertia': 'true' },
                            });
                            await settle();
                        });
                    },
                    fail: async () => {
                        await act(async () => {
                            reject(new Error('offline'));
                            await settle();
                        });
                    },
                });
            },
        ),
};

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

function pageObject(
    url: string,
    props: Record<string, unknown>,
    extra: Record<string, unknown> = {},
) {
    return {
        component: 'settings/workspace/webhooks',
        props,
        url: url.replace(window.location.origin, ''),
        version: null,
        flash: {},
        rescuedProps: [],
        rememberedState: {},
        ...extra,
    };
}

function Page(props: Parameters<typeof WebhooksPage>[0]) {
    // The app's header does this on every page.
    useLivePropsPoll({ only: CHROME, intervalMs: 60_000 });

    return <WebhooksPage {...props} />;
}

/** A full visit, as from the sidebar. The router starts only once per file. */
async function visit(
    query: string,
    props: Record<string, unknown> = {},
    extra: Record<string, unknown> = {},
) {
    document.body.innerHTML = '<div id="app"></div>';

    await act(async () => {
        await createInertiaApp({
            page: pageObject(PATH, propsFor(PATH)) as never,
            resolve: () => Page as never,
            http: client as never,
            setup: ({ App, props: appProps }) => {
                render(
                    <ConfirmProvider>
                        <App {...appProps} />
                    </ConfirmProvider>,
                );
            },
        });
    });
    await act(async () => {
        await settle();
        router.visit(PATH + query);
        await settle();
    });
    await lastCall().answer({ props, extra });
}

async function click(element: HTMLElement) {
    await act(async () => {
        fireEvent.click(element);
        await settle();
    });
}

/** Coming back to the tab refreshes the page in the background. */
async function refresh(): Promise<Call> {
    // It skips a refresh that follows another one too soon.
    now += 10_000;
    vi.setSystemTime(now);
    await act(async () => {
        window.dispatchEvent(new Event('focus'));
        await settle();
    });

    return lastCall();
}

const lastCall = () => calls[calls.length - 1];
const url = () => window.location.pathname + window.location.search;
const openWebhook = (name: string) =>
    click(
        screen.getByRole('link', {
            name: new RegExp(`^${name}\\s*deliveries$`),
        }),
    );
const log = () => screen.getByRole('region');
const toggle = (event: string) =>
    within(log()).getByRole('button', { name: new RegExp(`:\\s*${event}`) });
const GONE = 'This delivery is no longer in the log.';

beforeEach(() => {
    vi.useFakeTimers({
        toFake: ['Date'],
        now,
    });
    Element.prototype.scrollIntoView = vi.fn();
    window.scrollTo = vi.fn();
    vi.spyOn(console, 'error').mockImplementation(() => {});
    calls = [];
    logs = {
        w1: [row('d1', 'post.published'), row('d2', 'post.failed')],
        w2: [row('d3', 'comment.received', { webhook_id: 'w2' })],
    };
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('the webhooks page', () => {
    it('shows a new secret once, with what it is for, and keeps it out of a feedback screenshot', async () => {
        await visit('?webhook=w1', {
            flash: { success: null, error: null, webhookSecret: 'whsec_new' },
        });

        const secret = screen.getByRole('textbox', { name: 'Webhook secret' });
        expect(secret).toHaveValue('whsec_new');

        const card = secret.closest('[data-feedback-ignore]') as HTMLElement;
        expect(card).not.toBeNull();
        expect(card).toHaveTextContent(
            "Copy it now and store it somewhere safe. This is the only time you'll see it. Use it to check that a request really came from us: standardwebhooks.com",
        );
        expect(
            within(card).getByRole('link', { name: 'standardwebhooks.com' }),
        ).toHaveAttribute('href', 'https://www.standardwebhooks.com');
        expect(JSON.stringify(window.history.state)).not.toContain('whsec_');
    });

    it('has no secret card otherwise', async () => {
        await visit('?webhook=w1');

        expect(
            screen.queryByRole('textbox', { name: 'Webhook secret' }),
        ).toBeNull();
    });

    it('shows a secret that a background refresh picked up', async () => {
        await visit('?webhook=w1');

        const refreshed = await refresh();
        await refreshed.answer({
            props: {
                flash: {
                    success: null,
                    error: null,
                    webhookSecret: 'whsec_early',
                },
            },
        });

        expect(
            screen.getByRole('textbox', { name: 'Webhook secret' }),
        ).toHaveValue('whsec_early');

        // The redirect comes next and no longer has it.
        await (await refresh()).answer();
        expect(
            screen.getByRole('textbox', { name: 'Webhook secret' }),
        ).toHaveValue('whsec_early');
    });

    it("refreshes the open log along with the app's own data", async () => {
        await visit('?webhook=w1');
        expect(toggle('post.published')).toHaveTextContent('Failed');

        const refreshed = await refresh();
        expect(refreshed.url).toBe(`${PATH}?webhook=w1`);
        expect(refreshed.only?.toSorted()).toEqual([
            'deliveries',
            'delivery',
            'notifications',
            'selectedWebhookId',
            'webhooks',
        ]);

        logs.w1 = [row('d1', 'post.published', { status: 'delivered' })];
        await refreshed.answer();

        expect(toggle('post.published')).toHaveTextContent('Delivered');
    });
});

describe('a background refresh that is late', () => {
    it.each(['before', 'during'])(
        'cannot put back the log of the webhook that was open, started %s the visit',
        async (when) => {
            await visit('?webhook=w1');
            let late = when === 'before' ? await refresh() : null;
            await openWebhook('Second');
            const opened = lastCall();
            late ??= await refresh();

            await opened.answer();
            await late.answer();

            expect(url()).toBe(`${PATH}?webhook=w2`);
            expect(log()).toHaveAccessibleName('Deliveries: Second');
            expect(toggle('comment.received')).toBeInTheDocument();
            expect(
                screen.queryByRole('button', { name: /post\.published/ }),
            ).toBeNull();
            expect(late.aborted()).toBe(true);
        },
    );

    it('cannot close a delivery that was just opened, or open one that was just closed', async () => {
        await visit('?webhook=w1');

        const beforeOpening = await refresh();
        await click(toggle('post.published'));
        await lastCall().answer();
        await beforeOpening.answer();

        expect(url()).toBe(`${PATH}?webhook=w1&delivery=d1`);
        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'true',
        );

        const beforeClosing = await refresh();
        await click(toggle('post.published'));
        await beforeClosing.answer();

        expect(url()).toBe(`${PATH}?webhook=w1`);
        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
    });

    it('cannot bring back the filter that a test left', async () => {
        await visit('?webhook=w1&status=failed');

        await click(screen.getByRole('button', { name: 'Send test' }));
        const sent = lastCall();
        expect([sent.method, sent.url]).toEqual(['post', `${PATH}/w1/test`]);
        const late = await refresh();
        logs.w1 = [
            row('d9', 'webhook.test', { status: 'pending', attempts: 0 }),
            ...logs.w1,
        ];
        await sent.answer({ url: `${PATH}?webhook=w1` });
        await late.answer();

        expect(url()).toBe(`${PATH}?webhook=w1`);
        expect(toggle('webhook.test')).toHaveTextContent('Waiting');
    });

    it.each([
        ['Turn off', `${PATH}?webhook=w2`, 'Deliveries: Second'],
        ['Delete', PATH, null],
    ])(
        'cannot undo where "%s" of another webhook leads',
        async (item, next, opened) => {
            await visit('?webhook=w1');

            await click(
                screen.getByRole('button', { name: 'Actions for Second' }),
            );
            await click(screen.getByRole('menuitem', { name: item }));

            if (item === 'Delete') {
                await click(
                    screen.getByRole('button', { name: 'Delete webhook' }),
                );
            }

            const sent = lastCall();
            expect(sent.url).toBe(`${PATH}/w2`);
            const late = await refresh();
            await sent.answer({ url: next });
            await late.answer();

            expect(url()).toBe(next);
            expect(
                screen.queryByRole('region')?.getAttribute('aria-label') ??
                    null,
            ).toBe(opened);
        },
    );

    it('still loads what the sidebar was waiting for', async () => {
        await visit(
            '?webhook=w1',
            { billing: undefined },
            { deferredProps: { sidebar: ['billing'] } },
        );
        const sidebar = lastCall();
        expect(sidebar.only).toEqual(['billing']);

        await openWebhook('Second');
        await lastCall().answer();

        expect(sidebar.aborted()).toBe(true);
        const again = lastCall();
        expect([again.url, again.only]).toEqual([
            `${PATH}?webhook=w2`,
            ['billing'],
        ]);
        await again.answer();

        // Once is enough.
        const loaded = calls.length;
        await openWebhook('First');
        await lastCall().answer();
        expect(calls).toHaveLength(loaded + 1);
    });
});

describe('an opened delivery', () => {
    it('loads, and is kept out of a feedback screenshot', async () => {
        await visit('?webhook=w1');

        await click(toggle('post.published'));
        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        expect(screen.queryByText(GONE)).toBeNull();
        expect(lastCall().only).toEqual(['delivery']);
        await lastCall().answer();

        expect(url()).toBe(`${PATH}?webhook=w1&delivery=d1`);
        for (const text of [/"about": "d1"/, 'Server trouble']) {
            expect(
                screen.getByText(text).closest('[data-feedback-ignore]'),
            ).not.toBeNull();
        }
        // The row itself is useful in a report.
        expect(
            toggle('post.published').closest('[data-feedback-ignore]'),
        ).toBeNull();
    });

    it('is open when the page starts on its link', async () => {
        await visit('?webhook=w1&delivery=d2');

        expect(toggle('post.failed')).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText(/"about": "d2"/)).toBeInTheDocument();
    });

    it('says when it is gone, once the server has said so', async () => {
        await visit('?webhook=w1');

        await click(toggle('post.published'));
        expect(screen.queryByText(GONE)).toBeNull();
        await lastCall().answer({ props: { delivery: null } });

        expect(screen.getByText(GONE)).toBeInTheDocument();
    });

    it('closes again when the network fails', async () => {
        await visit('?webhook=w1');
        // Otherwise Inertia also throws the error.
        const stopListening = router.on('networkError', (event) =>
            event.preventDefault(),
        );

        await click(toggle('post.published'));
        await lastCall().fail();
        stopListening();

        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
        expect(screen.queryByText(GONE)).toBeNull();
    });

    it('gives way to the next one, also while it is loading', async () => {
        await visit('?webhook=w1');

        await click(toggle('post.published'));
        await click(toggle('post.failed'));
        await lastCall().answer();

        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
        expect(toggle('post.failed')).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText(/"about": "d2"/)).toBeInTheDocument();
    });

    it('can be closed while it is loading', async () => {
        await visit('?webhook=w1&delivery=d1');

        await click(toggle('post.failed'));
        const loading = lastCall();
        await click(toggle('post.failed'));
        await loading.answer();

        expect(loading.aborted()).toBe(true);
        expect(url()).toBe(`${PATH}?webhook=w1`);
        for (const event of ['post.published', 'post.failed']) {
            expect(toggle(event)).toHaveAttribute('aria-expanded', 'false');
        }
    });

    it.each([
        [
            'a test is sent',
            () => click(screen.getByRole('button', { name: 'Send test' })),
        ],
        ['its webhook is chosen again', () => openWebhook('First')],
    ])('closes when %s', async (_when, leave) => {
        await visit('?webhook=w1&delivery=d1');

        await leave();
        await lastCall().answer({ url: `${PATH}?webhook=w1` });

        expect(url()).toBe(`${PATH}?webhook=w1`);
        expect(screen.queryByText(GONE)).toBeNull();
        expect(toggle('post.published')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
    });
});

describe('the dialog', () => {
    const field = (label: string) =>
        within(screen.getByRole('dialog')).getByLabelText(label);
    const type = (label: string, value: string) =>
        fireEvent.change(field(label), { target: { value } });
    const submit = (name: string) =>
        click(within(screen.getByRole('dialog')).getByRole('button', { name }));

    async function openNew() {
        await visit('?webhook=w1');
        await click(screen.getByRole('button', { name: 'Add webhook' }));
        type('Name', 'n8n');
        type('URL', 'https://n8n.example.com/in');
        await click(screen.getByRole('checkbox', { name: 'Post failed' }));
    }

    it('adds a webhook, then closes and shows its secret', async () => {
        await openNew();
        await submit('Add webhook');

        const sent = lastCall();
        expect([sent.method, sent.url]).toEqual(['post', PATH]);
        expect(sent.data).toEqual({
            name: 'n8n',
            url: 'https://n8n.example.com/in',
            events: ['post.failed'],
        });

        logs.w3 = [];
        await sent.answer({
            url: `${PATH}?webhook=w3`,
            props: {
                webhooks: [webhook('w3', 'n8n'), ...webhooks],
                flash: {
                    success: null,
                    error: null,
                    webhookSecret: 'whsec_n8n',
                },
            },
        });

        expect(
            screen.getByRole('textbox', { name: 'Webhook secret' }),
        ).toHaveValue('whsec_n8n');
        expect(log()).toHaveAccessibleName('Deliveries: n8n');
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('saves changes to a webhook', async () => {
        await visit('?webhook=w1');
        await click(screen.getByRole('button', { name: 'Actions for Second' }));
        await click(screen.getByRole('menuitem', { name: 'Edit' }));
        type('Name', 'Renamed');
        await submit('Save changes');

        const sent = lastCall();
        expect([sent.method, sent.url]).toEqual(['patch', `${PATH}/w2`]);
        expect(sent.data).toEqual({
            name: 'Renamed',
            url: 'https://w2.example.com/in',
            events: ['post.published'],
        });

        await sent.answer({ url: `${PATH}?webhook=w2` });
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it.each([
        ['name', 'A workspace can have up to 10 webhooks.', 'Name'],
        ['url', 'Webhook URLs must use https.', 'URL'],
        ['events.0', 'The selected events.0 is invalid.', null],
    ])('shows what is wrong with %s', async (key, message, label) => {
        await openNew();
        await submit('Add webhook');
        await lastCall().answer({
            url: `${PATH}?webhook=w1`,
            props: { errors: { [key]: message } },
        });

        const dialog = within(screen.getByRole('dialog'));
        expect(dialog.getByText(message)).toBeInTheDocument();
        expect(
            label === null
                ? dialog.getByRole('group', { name: 'Events' })
                : dialog.getByLabelText(label),
        ).toHaveAccessibleDescription(message);

        if (label !== null) {
            expect(dialog.getByLabelText(label)).toBeInvalid();
        }

        // What was typed is still there.
        expect(dialog.getByLabelText('Name')).toHaveValue('n8n');
    });
});
