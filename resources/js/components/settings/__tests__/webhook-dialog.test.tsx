import { render, screen } from '@testing-library/react';
import { fireEvent } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import WebhookDialog from '@/components/settings/webhook-dialog';
import type { Webhook, WebhookEventOption } from '@/types/webhooks';

const events: WebhookEventOption[] = [
    {
        value: 'post.published',
        label: 'Post published',
        available: true,
        note: null,
    },
    {
        value: 'comment.received',
        label: 'Comment received',
        available: false,
        note: 'Comments are turned off on this server.',
    },
    {
        value: 'message.received',
        label: 'Message received',
        available: true,
        note: 'Not instant. Checked every 15 to 30 minutes.',
    },
];

const existing: Webhook = {
    id: 'w1',
    name: 'CRM sync',
    url: 'https://crm.example.com/in',
    events: ['comment.received', 'post.published'],
    enabled: true,
    status: 'working',
    disabled_reason: null,
    disabled_at: null,
    failing_since: null,
    last_delivered_at: null,
    created_by: null,
    created_at: null,
};

function show(webhook?: Webhook) {
    render(
        <WebhookDialog
            open
            onOpenChange={() => {}}
            events={events}
            webhook={webhook}
        />,
    );
}

const event = (name: string) => screen.getByRole('checkbox', { name });

describe('WebhookDialog', () => {
    it('disables an event the server never sends, and says why', () => {
        show();

        expect(event('Comment received')).toHaveAttribute(
            'aria-disabled',
            'true',
        );
        expect(event('Comment received')).toHaveAccessibleDescription(
            'Comments are turned off on this server.',
        );
        expect(event('Message received')).not.toHaveAttribute('aria-disabled');
        expect(event('Message received')).toHaveAccessibleDescription(
            'Not instant. Checked every 15 to 30 minutes.',
        );
    });

    it('needs at least one event', () => {
        show();
        const submit = screen.getByRole('button', { name: 'Add webhook' });

        expect(submit).toBeDisabled();

        fireEvent.click(event('Post published'));
        expect(event('Post published')).toBeChecked();
        expect(submit).toBeEnabled();

        fireEvent.click(event('Post published'));
        expect(submit).toBeDisabled();
    });

    it('starts from the webhook being edited, keeping an event that was switched off since', () => {
        show(existing);

        expect(screen.getByLabelText('Name')).toHaveValue('CRM sync');
        expect(screen.getByLabelText('URL')).toHaveValue(
            'https://crm.example.com/in',
        );
        expect(event('Post published')).toBeChecked();
        expect(event('Comment received')).toBeChecked();
        expect(event('Message received')).not.toBeChecked();
        expect(
            screen.getByRole('button', { name: 'Save changes' }),
        ).toBeEnabled();
    });

    it('lets an event that was switched off since be removed, but not added back', () => {
        show(existing);

        expect(event('Comment received')).not.toHaveAttribute('aria-disabled');

        fireEvent.click(event('Comment received'));

        expect(event('Comment received')).not.toBeChecked();
        expect(event('Comment received')).toHaveAttribute(
            'aria-disabled',
            'true',
        );
    });
});
