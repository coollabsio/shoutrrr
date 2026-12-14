import type { Page } from '@inertiajs/core';
import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import WebhooksController from '@/actions/App/Http/Controllers/Settings/WebhooksController';
import { Button, buttonVariants } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardTitle,
} from '@/components/ui/card';
import {
    ChevronRight,
    CircleAlert,
    CircleCheck,
    Clock,
} from '@/components/ui/icons';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { useLiveProps } from '@/hooks/use-live-props';
import { dayjs } from '@/lib/datetime/dayjs';
import { cn } from '@/lib/utils';
import type {
    Webhook,
    WebhookDelivery,
    WebhookDeliveryDetail,
    WebhookDeliveryPage,
} from '@/types/webhooks';

const CARD_ID = 'webhook-deliveries';

/** Everything that depends on which webhook is open, or that a send changes. */
export const LOG_PROPS = [
    'webhooks',
    'selectedWebhookId',
    'deliveries',
    'delivery',
];

/** How often, and for how long, to look for the result of a send someone asked for. */
const RESULT_POLL_MS = 2_000;
const RESULT_WAIT_MS = 20_000;

const FILTERS = [
    { value: 'all', label: 'All' },
    { value: 'delivered', label: 'Delivered' },
    { value: 'failed', label: 'Failed' },
    { value: 'pending', label: 'Waiting' },
];

const STATUS = {
    delivered: {
        label: 'Delivered',
        icon: CircleCheck,
        className: 'text-emerald-600 dark:text-emerald-400',
    },
    failed: {
        label: 'Failed',
        icon: CircleAlert,
        className: 'text-destructive',
    },
    pending: {
        label: 'Waiting',
        icon: Clock,
        className: 'text-muted-foreground',
    },
} as const;

/** Bring the log to the person who opened it: on a phone it is below the list. */
export function focusDeliveries(): void {
    const card = document.getElementById(CARD_ID);

    card?.scrollIntoView({ block: 'nearest' });
    card?.focus({ preventScroll: true });
}

/** Load what the page was still waiting for when its requests were dropped. */
function loadDeferred({ props, initialDeferredProps }: Page): void {
    const only = Object.values(initialDeferredProps ?? {})
        .flat()
        .filter((key) => props[key] === undefined);

    if (only.length > 0) {
        router.reload({ only, showProgress: false });
    }
}

/**
 * Options for every visit that changes what the log shows. Once it is there,
 * they drop the background refreshes that are still on their way. Those are for
 * the URL of before, and would put it back, with its rows.
 */
export function logVisit(onSuccess?: (page: Page) => void) {
    return {
        onSuccess: (page: Page) => {
            router.cancelAll({ sync: false });
            loadDeferred(page);
            onSuccess?.(page);
        },
    };
}

const toggleId = (deliveryId: string) => `delivery-toggle-${deliveryId}`;

/** Whether the next try is due, so its result can arrive at any moment. */
function isDue({ status, next_attempt_at }: WebhookDelivery): boolean {
    return (
        status === 'pending' &&
        (next_attempt_at === null || !dayjs(next_attempt_at).isAfter(dayjs()))
    );
}

/** The result of the latest try and what happens next, as one line. */
function summary(delivery: WebhookDelivery): string {
    const { status, attempts, response_status, error, duration_ms } = delivery;

    if (status === 'delivered') {
        return [
            response_status,
            duration_ms !== null && `${duration_ms} ms`,
            dayjs(delivery.delivered_at ?? undefined).fromNow(),
        ]
            .filter(Boolean)
            .join(', ');
    }

    const tried =
        attempts > 0 &&
        `tried ${attempts} ${attempts === 1 ? 'time' : 'times'}`;
    let next = attempts > 0 ? 'gave up' : 'not sent';

    if (status === 'pending') {
        next = isDue(delivery)
            ? 'waiting'
            : `next ${dayjs(delivery.next_attempt_at ?? undefined).fromNow()}`;
    }

    return [response_status ?? error?.replace(/\.$/, ''), tried, next]
        .filter(Boolean)
        .join(', ');
}

type Props = {
    webhook: Webhook;
    deliveries: WebhookDeliveryPage;
    /** The opened delivery, once it has loaded. */
    delivery: WebhookDeliveryDetail | null;
};

/** One webhook's delivery log. Give it a key per webhook. */
export default function WebhookDeliveries({
    webhook,
    deliveries,
    delivery,
}: Props) {
    const query = new URLSearchParams(usePage().url.split('?')[1]);
    const filter =
        FILTERS.find(({ value }) => value === query.get('status')) ??
        FILTERS[0];
    const status = filter.value === 'all' ? undefined : filter.value;
    const cursor = query.get('cursor') ?? undefined;

    // The URL has an opened delivery only once the server has answered for it.
    const [loadingId, setLoadingId] = useState<string | null>(null);
    const openId = loadingId ?? query.get('delivery');
    const [isSending, setIsSending] = useState(false);
    const [expectsResult, setExpectsResult] = useState(false);
    const hasDue = deliveries.data.some(isDue);

    // The result is in. What falls due later wasn't asked for.
    if (expectsResult && !hasDue) {
        setExpectsResult(false);
    }

    // Keeps "next in" honest, and shows retries that happen meanwhile.
    useLiveProps({ only: LOG_PROPS });

    useEffect(() => {
        if (!expectsResult) {
            return;
        }

        const poll = setInterval(() => {
            router.reload({ only: LOG_PROPS, showProgress: false });
        }, RESULT_POLL_MS);
        const giveUp = setTimeout(
            () => setExpectsResult(false),
            RESULT_WAIT_MS,
        );

        return () => {
            clearInterval(poll);
            clearTimeout(giveUp);
        };
    }, [expectsResult]);

    function logUrl(params: {
        status?: string;
        cursor?: string;
        delivery?: string;
    }): string {
        return WebhooksController.index({
            query: { webhook: webhook.id, ...params },
        }).url;
    }

    function toggle(id: string) {
        if (openId === id) {
            if (loadingId !== null) {
                router.cancelAll({ async: false });
            }

            // Nothing to ask the server.
            router.replace({
                url: logUrl({ status, cursor }),
                props: (props) => ({ ...props, delivery: null }),
                preserveState: true,
                preserveScroll: true,
                ...logVisit(),
            });

            return;
        }

        router.get(
            logUrl({ status, cursor, delivery: id }),
            {},
            {
                only: ['delivery'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setLoadingId(id),
                onFinish: () => setLoadingId(null),
                ...logVisit(),
            },
        );
    }

    function send(url: string, onSent?: () => void) {
        if (isSending) {
            return;
        }

        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setIsSending(true),
                onFinish: () => setIsSending(false),
                ...logVisit(({ props }) => {
                    const { deliveries: sent } =
                        props as unknown as Partial<Props>;

                    // Not there when the send was refused.
                    setExpectsResult(sent?.data.some(isDue) ?? false);
                    onSent?.();
                }),
            },
        );
    }

    const pageLink = {
        only: ['deliveries', 'delivery'],
        preserveState: true,
        preserveScroll: true,
        ...logVisit(focusDeliveries),
        className: buttonVariants({ variant: 'outline', size: 'sm' }),
    };

    return (
        <Card
            id={CARD_ID}
            role="region"
            aria-label={`Deliveries: ${webhook.name}`}
            tabIndex={-1}
            className="scroll-mt-20 outline-none"
        >
            <div className="flex flex-wrap items-center justify-between gap-3 px-(--card-spacing)">
                <div className="min-w-0 space-y-1.5">
                    <CardTitle className="break-words">
                        Deliveries: {webhook.name}
                    </CardTitle>
                    <CardDescription>
                        {webhook.enabled
                            ? 'The last 30 days.'
                            : 'Turn this webhook on to send a test or resend.'}
                    </CardDescription>
                </div>
                <div className="flex items-center gap-2">
                    <Select
                        items={FILTERS}
                        value={filter.value}
                        onValueChange={(value) =>
                            router.get(
                                logUrl({
                                    status:
                                        value === null || value === 'all'
                                            ? undefined
                                            : value,
                                }),
                                {},
                                {
                                    only: ['deliveries', 'delivery'],
                                    preserveState: true,
                                    preserveScroll: true,
                                    replace: true,
                                    ...logVisit(),
                                },
                            )
                        }
                    >
                        <SelectTrigger size="sm" aria-label="Filter deliveries">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent align="end" alignItemWithTrigger={false}>
                            {FILTERS.map(({ value, label }) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={!webhook.enabled}
                        onClick={() =>
                            send(WebhooksController.test(webhook.id).url)
                        }
                    >
                        Send test
                    </Button>
                </div>
            </div>
            <CardContent>
                {deliveries.data.length === 0 ? (
                    <p className="rounded-2xl border border-dashed p-6 text-center text-muted-foreground">
                        {status
                            ? `No ${filter.label.toLowerCase()} deliveries.`
                            : 'Nothing sent yet. Send a test to try it out.'}
                    </p>
                ) : (
                    <ul className="divide-y">
                        {deliveries.data.map((row) => (
                            <li key={row.id} className="py-1">
                                <DeliveryRow
                                    delivery={row}
                                    isOpen={openId === row.id}
                                    onToggle={() => toggle(row.id)}
                                    canResend={webhook.enabled}
                                    onResend={() =>
                                        send(
                                            WebhooksController.resend({
                                                webhook: webhook.id,
                                                delivery: row.id,
                                            }).url,
                                            // The button that was pressed is gone now.
                                            () =>
                                                document
                                                    .getElementById(
                                                        toggleId(row.id),
                                                    )
                                                    ?.focus(),
                                        )
                                    }
                                />
                                {openId === row.id && (
                                    <DeliveryDetail
                                        id={`delivery-${row.id}`}
                                        delivery={
                                            delivery?.id === row.id
                                                ? delivery
                                                : null
                                        }
                                        isLoading={loadingId === row.id}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {(cursor || deliveries.next_cursor) && (
                    <nav
                        aria-label="Deliveries pages"
                        className="mt-4 flex justify-end gap-2"
                    >
                        {cursor && (
                            <Link href={logUrl({ status })} {...pageLink}>
                                Newest
                            </Link>
                        )}
                        {deliveries.next_cursor && (
                            <Link
                                href={logUrl({
                                    status,
                                    cursor: deliveries.next_cursor,
                                })}
                                {...pageLink}
                            >
                                Older
                            </Link>
                        )}
                    </nav>
                )}
            </CardContent>
        </Card>
    );
}

function DeliveryRow({
    delivery,
    isOpen,
    onToggle,
    canResend,
    onResend,
}: {
    delivery: WebhookDelivery;
    isOpen: boolean;
    onToggle: () => void;
    canResend: boolean;
    onResend: () => void;
}) {
    const status = STATUS[delivery.status];

    return (
        <div className="flex items-center gap-2">
            <button
                type="button"
                id={toggleId(delivery.id)}
                aria-expanded={isOpen}
                aria-controls={isOpen ? `delivery-${delivery.id}` : undefined}
                onClick={onToggle}
                className="-ml-2 flex min-w-0 flex-1 items-center gap-2 rounded-xl p-2 text-left outline-none hover:bg-muted/50 focus-visible:ring-3 focus-visible:ring-ring/30"
            >
                <ChevronRight
                    aria-hidden
                    className={cn(
                        'size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none',
                        isOpen && 'rotate-90',
                    )}
                />
                <status.icon
                    aria-hidden
                    className={cn('size-4 shrink-0', status.className)}
                />
                <span className="sr-only">{status.label}: </span>
                <span className="min-w-0 flex-1">
                    <span className="block truncate font-mono text-xs">
                        {delivery.event}
                    </span>
                    <span className="block text-xs text-muted-foreground tabular-nums">
                        {summary(delivery)}
                    </span>
                </span>
            </button>
            {delivery.status !== 'pending' && (
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={!canResend}
                    aria-label={`Resend ${delivery.event} from ${dayjs(delivery.created_at ?? undefined).fromNow()}`}
                    onClick={onResend}
                >
                    Resend
                </Button>
            )}
        </div>
    );
}

function DeliveryDetail({
    id,
    delivery,
    isLoading,
}: {
    id: string;
    delivery: WebhookDeliveryDetail | null;
    isLoading: boolean;
}) {
    if (delivery === null) {
        return (
            <div id={id} className="px-2 pt-1 pb-3" aria-busy={isLoading}>
                {isLoading ? (
                    <Skeleton className="h-32 w-full rounded-xl" />
                ) : (
                    <p className="text-xs text-muted-foreground">
                        This delivery is no longer in the log.
                    </p>
                )}
            </div>
        );
    }

    return (
        // Can be a private message, so it stays out of feedback screenshots.
        <div id={id} data-feedback-ignore className="space-y-3 px-2 pt-1 pb-3">
            <PlainText label="What we sent">
                {JSON.stringify(delivery.body, null, 2)}
            </PlainText>
            {delivery.response_excerpt ? (
                <PlainText label="What came back">
                    {delivery.response_excerpt}
                </PlainText>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {delivery.response_status === null
                        ? 'No answer yet.'
                        : 'The answer had no text.'}
                </p>
            )}
        </div>
    );
}

/** Text written by strangers. Never render it as HTML or turn it into links. */
function PlainText({ label, children }: { label: string; children: string }) {
    return (
        <figure className="space-y-1.5">
            <figcaption className="text-xs font-medium">{label}</figcaption>
            <pre
                // Focusable, so it can be scrolled with the keyboard.
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex
                tabIndex={0}
                aria-label={label}
                className="max-h-72 overflow-y-auto rounded-xl bg-muted/50 p-3 font-mono text-xs [overflow-wrap:anywhere] break-words whitespace-pre-wrap outline-none focus-visible:ring-3 focus-visible:ring-ring/30"
            >
                {children}
            </pre>
        </figure>
    );
}
