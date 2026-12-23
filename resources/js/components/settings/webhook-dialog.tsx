import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

import WebhooksController from '@/actions/App/Http/Controllers/Settings/WebhooksController';
import InputError from '@/components/common/input-error';
import { logVisit } from '@/components/settings/webhook-deliveries';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import type { Webhook, WebhookEventOption } from '@/types/webhooks';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    events: WebhookEventOption[];
    /** The webhook to edit. Leave it out to add one. */
    webhook?: Webhook;
};

/** Reads `webhook` once: give the dialog a new key each time it opens. */
export default function WebhookDialog({
    open,
    onOpenChange,
    events,
    webhook,
}: Props) {
    const form = useForm({
        name: webhook?.name ?? '',
        url: webhook?.url ?? '',
        events: webhook?.events ?? [],
    });
    // A rejected event comes back as `events.0`, not `events`.
    const eventsError = Object.entries(form.errors).find(
        ([field]) => field === 'events' || field.startsWith('events.'),
    )?.[1];

    function toggleEvent(value: string, checked: boolean) {
        form.setData(
            'events',
            checked
                ? [...form.data.events, value]
                : form.data.events.filter((event) => event !== value),
        );
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        const onSuccess = () => onOpenChange(false);

        if (webhook) {
            form.patch(WebhooksController.update(webhook.id).url, {
                preserveScroll: true,
                ...logVisit(onSuccess),
            });
        } else {
            // Scrolls up once it is added, to the secret that is shown only now.
            // Without logVisit(), which could drop the refresh that got the secret.
            form.post(WebhooksController.store().url, {
                preserveScroll: 'errors',
                onSuccess,
            });
        }
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {webhook ? 'Edit webhook' : 'Add a webhook'}
                    </DialogTitle>
                    <DialogDescription>
                        {webhook
                            ? 'Deliveries that are still waiting go to the URL you save.'
                            : "We send a signed request to your URL when something happens. You'll see the signing secret once, right after."}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="webhook-name">Name</Label>
                        <Input
                            id="webhook-name"
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            placeholder="n8n automations"
                            maxLength={100}
                            required
                            aria-invalid={!!form.errors.name}
                            aria-describedby="webhook-name-error"
                        />
                        <InputError
                            id="webhook-name-error"
                            message={form.errors.name}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="webhook-url">URL</Label>
                        <Input
                            id="webhook-url"
                            type="url"
                            value={form.data.url}
                            onChange={(event) =>
                                form.setData('url', event.target.value)
                            }
                            placeholder="https://example.com/webhooks"
                            maxLength={2048}
                            autoComplete="off"
                            required
                            aria-invalid={!!form.errors.url}
                            aria-describedby="webhook-url-error"
                        />
                        <InputError
                            id="webhook-url-error"
                            message={form.errors.url}
                        />
                    </div>

                    <fieldset
                        className="grid gap-3"
                        aria-describedby="webhook-events-error"
                    >
                        <legend className="mb-3 text-sm leading-none font-medium">
                            Events
                        </legend>
                        {events.map((option) => {
                            const id = `webhook-event-${option.value}`;

                            return (
                                <div
                                    key={option.value}
                                    className="flex items-start gap-3"
                                >
                                    <Checkbox
                                        id={id}
                                        checked={form.data.events.includes(
                                            option.value,
                                        )}
                                        onCheckedChange={(checked) =>
                                            toggleEvent(option.value, checked)
                                        }
                                        // An event the server stopped sending can still be removed, but not added.
                                        disabled={
                                            !option.available &&
                                            !form.data.events.includes(
                                                option.value,
                                            )
                                        }
                                        aria-describedby={
                                            option.note
                                                ? `${id}-note`
                                                : undefined
                                        }
                                    />
                                    <div className="grid gap-1">
                                        <Label
                                            htmlFor={id}
                                            className={cn(
                                                'font-normal',
                                                option.available
                                                    ? 'cursor-pointer'
                                                    : 'text-muted-foreground',
                                            )}
                                        >
                                            {option.label}
                                        </Label>
                                        {option.note && (
                                            <p
                                                id={`${id}-note`}
                                                className="text-xs text-muted-foreground"
                                            >
                                                {option.note}
                                            </p>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                        <InputError
                            id="webhook-events-error"
                            message={eventsError}
                        />
                    </fieldset>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing || form.data.events.length === 0
                            }
                        >
                            {webhook ? 'Save changes' : 'Add webhook'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
