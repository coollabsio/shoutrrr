export type Webhook = {
    id: string;
    name: string;
    url: string;
    events: string[];
    enabled: boolean;
    status: 'working' | 'failing' | 'off';
    disabled_reason: 'manual' | 'gone' | 'failing' | null;
    disabled_at: string | null;
    failing_since: string | null;
    last_delivered_at: string | null;
    created_by: { name: string; is_member: boolean } | null;
    created_at: string | null;
};

export type WebhookEventOption = {
    value: string;
    label: string;
    available: boolean;
    note: string | null;
};

export type WebhookDeliveryStatus = 'pending' | 'delivered' | 'failed';

export type WebhookDelivery = {
    id: string;
    webhook_id: string;
    event: string;
    status: WebhookDeliveryStatus;
    attempts: number;
    response_status: number | null;
    error: string | null;
    duration_ms: number | null;
    next_attempt_at: string | null;
    delivered_at: string | null;
    created_at: string | null;
};

/** One delivery with what was sent and answered. Both are text from strangers: render them as plain text. */
export type WebhookDeliveryDetail = WebhookDelivery & {
    body: Record<string, unknown>;
    response_excerpt: string | null;
};

export type WebhookDeliveryPage = {
    data: WebhookDelivery[];
    next_cursor: string | null;
    has_more: boolean;
};
