import type * as InertiaReact from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import WebhookDeliveries from '@/components/settings/webhook-deliveries';
import type {
    Webhook,
    WebhookDelivery,
    WebhookDeliveryDetail,
    WebhookDeliveryPage,
} from '@/types/webhooks';

const router = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    reload: vi.fn(),
    cancelAll: vi.fn(),
}));
const page = vi.hoisted(() => ({
    url: '/settings/workspace/webhooks?webhook=w1',
}));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof InertiaReact>()),
    router,
    usePage: () => ({ url: page.url, props: {} }),
}));

vi.mock('@/hooks/use-live-props', () => ({ useLiveProps: vi.fn() }));

const webhook: Webhook = {
    id: 'w1',
    name: 'n8n automations',
    url: 'https://n8n.example.com/hook/1',
    events: ['post.published'],
    enabled: true,
    status: 'working',
    disabled_reason: null,
    disabled_at: null,
    failing_since: null,
    last_delivered_at: null,
    created_by: null,
    created_at: null,
};

const delivery = (
    overrides: Partial<WebhookDelivery> = {},
): WebhookDelivery => ({
    id: 'd1',
    webhook_id: 'w1',
    event: 'post.published',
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

const pending = (overrides: Partial<WebhookDelivery> = {}) =>
    delivery({ status: 'pending', attempts: 3, ...overrides });

function tree(
    rows: WebhookDelivery[],
    props: {
        detail?: WebhookDeliveryDetail;
        webhook?: Webhook;
        page?: Partial<WebhookDeliveryPage>;
    } = {},
) {
    return (
        <WebhookDeliveries
            webhook={props.webhook ?? webhook}
            deliveries={{
                data: rows,
                next_cursor: null,
                has_more: false,
                ...props.page,
            }}
            delivery={props.detail ?? null}
        />
    );
}

/** The server's redirect after a send has loaded, with these rows. */
function answerPost(data: WebhookDelivery[]) {
    act(() => {
        router.post.mock.calls[0]?.[2].onSuccess({
            props: { deliveries: { data } },
        });
    });
}

/** One second at a time, so React runs its effects in between. */
function pass(seconds: number) {
    for (let second = 0; second < seconds; second += 1) {
        act(() => {
            vi.advanceTimersByTime(1000);
        });
    }
}

const toggleOf = (event: string) =>
    screen.getByRole('button', { name: new RegExp(`:\\s*${event}`) });

beforeEach(() => {
    vi.useFakeTimers({ now: new Date('2026-12-14T12:00:00Z') });
    page.url = '/settings/workspace/webhooks?webhook=w1';
});

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
});

describe('WebhookDeliveries', () => {
    it.each([
        [
            'delivered',
            delivery({
                status: 'delivered',
                attempts: 1,
                response_status: 200,
                error: null,
                duration_ms: 84,
                delivered_at: '2026-12-14T11:58:00Z',
            }),
            'Delivered',
            '200, 84 ms, 2 minutes ago',
        ],
        [
            'between tries',
            pending({ next_attempt_at: '2026-12-14T12:28:00Z' }),
            'Waiting',
            '500, tried 3 times, next in 28 minutes',
        ],
        [
            'past its next try',
            pending({ next_attempt_at: '2026-12-14T11:59:00Z' }),
            'Waiting',
            '500, tried 3 times, waiting',
        ],
        [
            'resent, its last result cleared',
            pending({ response_status: null, error: null }),
            'Waiting',
            'tried 3 times, waiting',
        ],
        [
            'never tried',
            pending({ attempts: 0, response_status: null, error: null }),
            'Waiting',
            'waiting',
        ],
        ['given up', delivery(), 'Failed', '500, tried 8 times, gave up'],
        [
            'given up without an answer',
            delivery({
                attempts: 1,
                response_status: null,
                error: 'The receiver took too long.',
            }),
            'Failed',
            'The receiver took too long, tried 1 time, gave up',
        ],
        [
            'never sent',
            delivery({
                attempts: 0,
                response_status: null,
                error: 'The webhook was turned off.',
            }),
            'Failed',
            'The webhook was turned off, not sent',
        ],
    ])('describes a delivery that is %s', (_state, row, status, summary) => {
        render(tree([row]));

        const toggle = toggleOf('post.published');
        expect(toggle).toHaveTextContent(status);
        expect(toggle).toHaveTextContent(summary);
    });

    it('opens one delivery and shows what was sent and answered as plain text', () => {
        const { rerender, container } = render(tree([delivery()]));
        const toggle = toggleOf('post.published');
        expect(toggle).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(toggle);

        expect(router.get).toHaveBeenCalledWith(
            '/settings/workspace/webhooks?webhook=w1&delivery=d1',
            {},
            expect.objectContaining({ only: ['delivery'], replace: true }),
        );

        page.url = '/settings/workspace/webhooks?webhook=w1&delivery=d1';
        rerender(
            tree([delivery()], {
                detail: {
                    ...delivery(),
                    body: { data: { text: '<img src=x onerror=alert(1)>' } },
                    response_excerpt: '<script>alert(1)</script>',
                },
            }),
        );

        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(
            screen.getByText(/<img src=x onerror=alert\(1\)>/),
        ).toBeInTheDocument();
        expect(
            screen.getByText('<script>alert(1)</script>'),
        ).toBeInTheDocument();
        expect(container.querySelector('img, script')).toBeNull();
    });

    it('resends a finished delivery, not one that is waiting', () => {
        render(tree([delivery(), pending({ id: 'd2', event: 'post.failed' })]));

        expect(
            screen.queryByRole('button', { name: /Resend post\.failed/ }),
        ).toBeNull();
        fireEvent.click(
            screen.getByRole('button', { name: /^Resend post\.published/ }),
        );

        expect(router.post).toHaveBeenCalledWith(
            '/settings/workspace/webhooks/w1/deliveries/d1/resend',
            {},
            expect.anything(),
        );

        // The button goes away with the result, so focus moves to its row.
        answerPost([pending()]);
        expect(toggleOf('post.published')).toHaveFocus();
    });

    it('sends nothing while the webhook is off, and says so', () => {
        render(
            tree([delivery()], {
                webhook: { ...webhook, enabled: false, status: 'off' },
            }),
        );

        expect(
            screen.getByRole('button', { name: 'Send test' }),
        ).toBeDisabled();
        expect(screen.getByRole('button', { name: /^Resend/ })).toBeDisabled();
        expect(
            screen.getByText('Turn this webhook on to send a test or resend.'),
        ).toBeInTheDocument();
    });

    it('looks for the result of a test until it arrives', () => {
        const { rerender } = render(tree([]));
        const waiting = pending({ event: 'webhook.test', attempts: 0 });

        fireEvent.click(screen.getByRole('button', { name: 'Send test' }));
        rerender(tree([waiting]));
        answerPost([waiting]);
        pass(2);
        expect(router.reload).toHaveBeenCalledTimes(1);

        rerender(tree([{ ...waiting, status: 'delivered' }]));
        pass(60);
        expect(router.reload).toHaveBeenCalledTimes(1);

        // Something else that falls due later is nobody's test.
        rerender(tree([pending({ id: 'd2' })]));
        pass(10);
        expect(router.reload).toHaveBeenCalledTimes(1);
    });

    it('does not look for a result when the send was refused', () => {
        const { rerender } = render(tree([]));

        fireEvent.click(screen.getByRole('button', { name: 'Send test' }));
        answerPost([]);
        rerender(tree([pending()]));
        pass(10);

        expect(router.reload).not.toHaveBeenCalled();
    });

    it('stops looking for a result that does not come', () => {
        const { rerender } = render(tree([delivery()]));

        fireEvent.click(screen.getByRole('button', { name: /^Resend/ }));
        rerender(tree([pending()]));
        answerPost([pending()]);
        pass(120);

        // Every 2 seconds for 20 seconds.
        expect(router.reload).toHaveBeenCalledTimes(10);
    });

    it('says what to do with an empty log, and when a filter hides everything', () => {
        const { unmount } = render(tree([]));
        expect(
            screen.getByText('Nothing sent yet. Send a test to try it out.'),
        ).toBeInTheDocument();
        unmount();

        page.url = '/settings/workspace/webhooks?webhook=w1&status=failed';
        render(tree([]));
        expect(screen.getByText('No failed deliveries.')).toBeInTheDocument();
        // The filter shows its name, not the raw value.
        expect(
            screen.getByRole('combobox', { name: 'Filter deliveries' }),
        ).toHaveTextContent('Failed');
    });

    it('links to older deliveries, and back to the newest', () => {
        page.url =
            '/settings/workspace/webhooks?webhook=w1&status=failed&cursor=abc&delivery=d9';
        render(
            tree([delivery()], {
                page: { has_more: true, next_cursor: 'def' },
            }),
        );

        expect(screen.getByRole('link', { name: 'Older' })).toHaveAttribute(
            'href',
            '/settings/workspace/webhooks?webhook=w1&status=failed&cursor=def',
        );
        expect(screen.getByRole('link', { name: 'Newest' })).toHaveAttribute(
            'href',
            '/settings/workspace/webhooks?webhook=w1&status=failed',
        );
    });
});
