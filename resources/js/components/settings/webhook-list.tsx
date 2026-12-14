import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

import WebhooksController from '@/actions/App/Http/Controllers/Settings/WebhooksController';
import { useConfirm } from '@/components/common/confirm-dialog';
import { focusDeliveries } from '@/components/settings/webhook-deliveries';
import WebhookDialog from '@/components/settings/webhook-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    AlertTriangle,
    CircleCheck,
    MoreHorizontal,
    PauseCircle,
    Plus,
    Webhook as WebhookIcon,
} from '@/components/ui/icons';
import { dayjs } from '@/lib/datetime/dayjs';
import { cn } from '@/lib/utils';
import type { Webhook, WebhookEventOption } from '@/types/webhooks';

const STATUS = {
    working: { label: 'Working', variant: 'success', icon: CircleCheck },
    failing: { label: 'Failing', variant: 'warning', icon: AlertTriangle },
    off: { label: 'Turned off', variant: 'secondary', icon: PauseCircle },
} as const;

/** Why a webhook is off. Null when someone turned it off by hand. */
function offReason(webhook: Webhook): string | null {
    if (webhook.enabled) {
        return null;
    }

    if (webhook.disabled_reason === 'gone') {
        return 'The receiver asked us to stop';
    }

    if (webhook.disabled_reason !== 'failing') {
        return null;
    }

    // A new URL forgets the failures, so the streak can be missing.
    if (webhook.failing_since === null) {
        return 'Turned off after it kept failing';
    }

    const days = dayjs(webhook.disabled_at ?? undefined).diff(
        webhook.failing_since,
        'day',
    );

    return `Failing for ${days} days`;
}

function summary({ events, created_by, last_delivered_at }: Webhook): string {
    return [
        `${events.length} ${events.length === 1 ? 'event' : 'events'}`,
        created_by &&
            `added by ${created_by.name}${created_by.is_member ? '' : ' (no longer a member)'}`,
        last_delivered_at
            ? `last delivered ${dayjs(last_delivered_at).fromNow()}`
            : 'nothing delivered yet',
    ]
        .filter(Boolean)
        .join(' · ');
}

type Props = {
    webhooks: Webhook[];
    events: WebhookEventOption[];
    limit: number;
    selectedWebhookId: string | null;
};

export default function WebhookList({
    webhooks,
    events,
    limit,
    selectedWebhookId,
}: Props) {
    const confirm = useConfirm();
    const [dialog, setDialog] = useState<{
        open: boolean;
        opened: number;
        webhook?: Webhook;
    }>({ open: false, opened: 0 });
    const isFull = webhooks.length >= limit;

    function openDialog(webhook?: Webhook) {
        setDialog(({ opened }) => ({
            open: true,
            opened: opened + 1,
            webhook,
        }));
    }

    function setEnabled(webhook: Webhook, enabled: boolean) {
        router.patch(
            WebhooksController.update(webhook.id).url,
            { enabled },
            { preserveScroll: true },
        );
    }

    async function rotateSecret(webhook: Webhook) {
        const confirmed = await confirm({
            title: `Rotate the secret of “${webhook.name}”?`,
            description: 'The old secret keeps working for 24 hours.',
            actionLabel: 'Rotate secret',
        });

        if (confirmed) {
            // Scrolls up, to the secret that is shown only now.
            router.post(WebhooksController.rotateSecret(webhook.id).url);
        }
    }

    async function remove(webhook: Webhook) {
        const confirmed = await confirm({
            title: `Delete “${webhook.name}”?`,
            description:
                'Events stop right away and the delivery log is deleted.',
            actionLabel: 'Delete webhook',
            destructive: true,
        });

        if (confirmed) {
            router.delete(WebhooksController.destroy(webhook.id).url, {
                preserveScroll: true,
            });
        }
    }

    const addButton = (
        <Button size="sm" disabled={isFull} onClick={() => openDialog()}>
            <Plus className="size-4" />
            Add webhook
        </Button>
    );

    return (
        <Card>
            <CardHeader>
                <CardTitle>Webhooks</CardTitle>
                <CardDescription>
                    Send events to your own apps as they happen.
                    {isFull &&
                        ` You have all ${limit} webhooks a workspace can have. Delete one to add another.`}
                </CardDescription>
                {webhooks.length > 0 && <CardAction>{addButton}</CardAction>}
            </CardHeader>
            <CardContent>
                {webhooks.length === 0 ? (
                    <Empty>
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <WebhookIcon />
                            </EmptyMedia>
                            <EmptyTitle>No webhooks yet</EmptyTitle>
                            <EmptyDescription>
                                Add a URL and choose which events it gets.
                            </EmptyDescription>
                        </EmptyHeader>
                        <EmptyContent>{addButton}</EmptyContent>
                    </Empty>
                ) : (
                    <ul className="-mx-3 space-y-1">
                        {webhooks.map((webhook) => {
                            const status = STATUS[webhook.status];
                            const reason = offReason(webhook);
                            const isSelected = webhook.id === selectedWebhookId;

                            return (
                                <li
                                    key={webhook.id}
                                    className={cn(
                                        'relative flex items-start gap-2 rounded-2xl p-3 hover:bg-muted/50',
                                        isSelected && 'bg-muted',
                                    )}
                                >
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <div className="flex items-center gap-2">
                                            {/* Covers the whole row, so all of it opens the log. */}
                                            <Link
                                                href={WebhooksController.index({
                                                    query: {
                                                        webhook: webhook.id,
                                                    },
                                                })}
                                                only={[
                                                    'webhooks',
                                                    'selectedWebhookId',
                                                    'deliveries',
                                                    'delivery',
                                                ]}
                                                preserveState
                                                preserveScroll
                                                onSuccess={focusDeliveries}
                                                aria-current={
                                                    isSelected || undefined
                                                }
                                                className="truncate font-medium outline-none after:absolute after:inset-0 after:rounded-2xl focus-visible:after:ring-3 focus-visible:after:ring-ring/30"
                                            >
                                                {webhook.name}
                                                <span className="sr-only">
                                                    {' '}
                                                    deliveries
                                                </span>
                                            </Link>
                                            <Badge variant={status.variant}>
                                                <status.icon aria-hidden />
                                                {status.label}
                                            </Badge>
                                        </div>
                                        <p
                                            className="truncate font-mono text-xs text-muted-foreground"
                                            title={webhook.url}
                                        >
                                            {webhook.url}
                                        </p>
                                        {reason && (
                                            <p className="text-xs">{reason}</p>
                                        )}
                                        <p className="text-xs text-muted-foreground">
                                            {summary(webhook)}
                                        </p>
                                    </div>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger
                                            render={
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    className="relative z-10"
                                                    aria-label={`Actions for ${webhook.name}`}
                                                />
                                            }
                                        >
                                            <MoreHorizontal className="size-4" />
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    openDialog(webhook)
                                                }
                                            >
                                                Edit
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    setEnabled(
                                                        webhook,
                                                        !webhook.enabled,
                                                    )
                                                }
                                            >
                                                {webhook.enabled
                                                    ? 'Turn off'
                                                    : 'Turn on'}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    rotateSecret(webhook)
                                                }
                                            >
                                                Rotate secret
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                variant="destructive"
                                                onClick={() => remove(webhook)}
                                            >
                                                Delete
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
            <WebhookDialog
                key={dialog.opened}
                open={dialog.open}
                onOpenChange={(open) =>
                    setDialog((current) => ({ ...current, open }))
                }
                events={events}
                webhook={dialog.webhook}
            />
        </Card>
    );
}
