import { describe, expect, it } from 'vitest';

import { workspaceSettingsNavItems } from '../workspace-settings-nav';

describe('workspaceSettingsNavItems', () => {
    it('shows Connected agents to a member without settings-manage', () => {
        const items = workspaceSettingsNavItems({
            permissions: [],
            billingEnabled: false,
        });

        expect(items.map((item) => item.title)).toContain('Connected agents');
    });

    it('always includes overview and members', () => {
        const keys = workspaceSettingsNavItems({
            permissions: [],
            billingEnabled: false,
        }).map((item) => item.key);

        expect(keys).toEqual(['overview', 'members', 'agents']);
    });

    it('puts Webhooks after API keys, with the same permission', () => {
        const items = workspaceSettingsNavItems({
            permissions: [
                'workspace.settings.manage',
                'workspace.billing.manage',
            ],
            billingEnabled: true,
        });

        expect(items.map((item) => item.title)).toEqual([
            'Overview',
            'Members',
            'Connected agents',
            'API keys',
            'Webhooks',
            'Subscription',
        ]);
        expect(items.map((item) => item.key)).toContain('webhooks');
    });

    it('adds API keys only with the settings-manage permission', () => {
        const keys = workspaceSettingsNavItems({
            permissions: ['workspace.settings.manage'],
            billingEnabled: false,
        }).map((item) => item.key);

        expect(keys).toContain('apiKeys');
    });

    it('adds subscription only when billing is enabled and manageable', () => {
        expect(
            workspaceSettingsNavItems({
                permissions: ['workspace.billing.manage'],
                billingEnabled: false,
            }).map((item) => item.key),
        ).not.toContain('subscription');

        expect(
            workspaceSettingsNavItems({
                permissions: ['workspace.billing.manage'],
                billingEnabled: true,
            }).map((item) => item.key),
        ).toContain('subscription');
    });
});
