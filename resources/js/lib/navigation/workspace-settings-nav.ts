import type { Link } from '@inertiajs/react';

import BillingController from '@/actions/App/Http/Controllers/BillingController';
import ApiKeysController from '@/actions/App/Http/Controllers/Settings/ApiKeysController';
import ConnectedAgentsController from '@/actions/App/Http/Controllers/Settings/ConnectedAgentsController';
import WebhooksController from '@/actions/App/Http/Controllers/Settings/WebhooksController';
import WorkspaceSettingsController from '@/actions/App/Http/Controllers/Settings/WorkspaceSettingsController';

export type WorkspaceSettingsNavKey =
    | 'overview'
    | 'members'
    | 'agents'
    | 'apiKeys'
    | 'webhooks'
    | 'subscription';

export type WorkspaceSettingsNavItem = {
    key: WorkspaceSettingsNavKey;
    title: string;
    href: NonNullable<Parameters<typeof Link>[0]['href']>;
};

export function workspaceSettingsNavItems({
    permissions,
    billingEnabled,
}: {
    permissions: string[];
    billingEnabled: boolean;
}): WorkspaceSettingsNavItem[] {
    const canManageSettings = permissions.includes('workspace.settings.manage');
    const canManageBilling = permissions.includes('workspace.billing.manage');

    const items: WorkspaceSettingsNavItem[] = [
        {
            key: 'overview',
            title: 'Overview',
            href: WorkspaceSettingsController.showOverview(),
        },
        {
            key: 'members',
            title: 'Members',
            href: WorkspaceSettingsController.showMembers(),
        },
        {
            key: 'agents',
            title: 'Connected agents',
            href: ConnectedAgentsController.index(),
        },
    ];

    if (canManageSettings) {
        items.push(
            {
                key: 'apiKeys',
                title: 'API keys',
                href: ApiKeysController.index(),
            },
            {
                key: 'webhooks',
                title: 'Webhooks',
                href: WebhooksController.index(),
            },
        );
    }

    if (billingEnabled && canManageBilling) {
        items.push({
            key: 'subscription',
            title: 'Subscription',
            href: BillingController.index(),
        });
    }

    return items;
}
