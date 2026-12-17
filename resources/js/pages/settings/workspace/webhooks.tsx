import { Head } from '@inertiajs/react';

import WebhooksController from '@/actions/App/Http/Controllers/Settings/WebhooksController';
import WorkspaceSettingsController from '@/actions/App/Http/Controllers/Settings/WorkspaceSettingsController';
import { SecretReveal } from '@/components/settings/secret-reveal';
import WebhookDeliveries from '@/components/settings/webhook-deliveries';
import WebhookList from '@/components/settings/webhook-list';
import { useFlashedSecret } from '@/hooks/use-flashed-secret';
import type {
    Webhook,
    WebhookDeliveryDetail,
    WebhookDeliveryPage,
    WebhookEventOption,
} from '@/types/webhooks';

type Props = {
    webhooks: Webhook[];
    events: WebhookEventOption[];
    limit: number;
    selectedWebhookId: string | null;
    deliveries: WebhookDeliveryPage | null;
    delivery: WebhookDeliveryDetail | null;
};

export default function Webhooks({
    webhooks,
    events,
    limit,
    selectedWebhookId,
    deliveries,
    delivery,
}: Props) {
    const secret = useFlashedSecret('webhookSecret');
    const selected = webhooks.find(({ id }) => id === selectedWebhookId);

    return (
        <>
            <Head title="Webhooks" />

            <div className="space-y-6">
                {secret && (
                    <SecretReveal
                        key={secret}
                        title="Webhook secret"
                        description={
                            <>
                                Copy it now and store it somewhere safe. This is
                                the only time you&apos;ll see it. Use it to
                                check that a request really came from us:{' '}
                                <a
                                    href="https://www.standardwebhooks.com"
                                    target="_blank"
                                    rel="noreferrer"
                                    className="underline underline-offset-4"
                                >
                                    standardwebhooks.com
                                </a>
                            </>
                        }
                        value={secret}
                        label="Webhook secret"
                    />
                )}

                <WebhookList
                    webhooks={webhooks}
                    events={events}
                    limit={limit}
                    selectedWebhookId={selectedWebhookId}
                />

                {selected && deliveries ? (
                    <WebhookDeliveries
                        key={selected.id}
                        webhook={selected}
                        deliveries={deliveries}
                        delivery={delivery}
                    />
                ) : (
                    webhooks.length > 0 && (
                        <p className="text-center text-sm text-muted-foreground">
                            Choose a webhook to see its deliveries.
                        </p>
                    )
                )}
            </div>
        </>
    );
}

Webhooks.layout = {
    breadcrumbs: [
        {
            title: 'Workspace settings',
            href: WorkspaceSettingsController.showOverview().url,
        },
        {
            title: 'Webhooks',
            href: WebhooksController.index().url,
        },
    ],
};
