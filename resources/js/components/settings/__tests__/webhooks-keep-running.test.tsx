import type * as InertiaReact from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import RemoveMemberDialog from '@/components/settings/remove-member-dialog';
import ConnectedAgents from '@/pages/settings/workspace/agents';
import ApiKeys from '@/pages/settings/workspace/api-keys';

const confirm = vi.hoisted(() => vi.fn());

vi.mock('@/components/common/confirm-dialog', () => ({
    useConfirm: () => confirm,
}));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof InertiaReact>()),
    Head: () => null,
    router: { delete: vi.fn() },
    usePage: () => ({ props: {} }),
}));

async function choose(menu: string, item: string) {
    fireEvent.click(screen.getByRole('button', { name: menu }));
    fireEvent.click(await screen.findByRole('menuitem', { name: item }));
}

beforeEach(() => confirm.mockReset().mockResolvedValue(false));

describe('taking away access says that webhooks stay', () => {
    it('when disconnecting an agent', async () => {
        render(
            <ConnectedAgents
                agents={[
                    {
                        id: 'g1',
                        agent_name: 'Claude',
                        user: { id: 'u1', name: 'Ada', email: 'a@example.com' },
                        access: 'full',
                        connected_at: '2026-12-01T10:00:00Z',
                        last_used_at: null,
                    },
                ]}
                canManage
                mcpUrl="https://example.com/mcp"
            />,
        );

        await choose('Actions for Claude', 'Disconnect');

        expect(confirm).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
                description:
                    'This agent loses access to this workspace immediately. It can be connected again later. Webhooks it added keep running. Check them under Webhooks.',
            }),
        );
    });

    it('when revoking an API key', async () => {
        render(
            <ApiKeys
                apiKeys={[
                    {
                        id: 'k1',
                        name: 'CI',
                        last_four: 'abcd',
                        scope: 'write',
                        last_used_at: null,
                        expires_at: null,
                        created_at: '2026-12-01T10:00:00Z',
                    },
                ]}
            />,
        );

        await choose('Actions for CI', 'Revoke key');

        expect(confirm).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
                description:
                    'Anything using this key loses access immediately. This cannot be undone. Webhooks it added keep running. Check them under Webhooks.',
            }),
        );
    });

    it('when removing a member', () => {
        render(
            <RemoveMemberDialog
                member={{
                    id: 'm1',
                    user_id: 'u1',
                    name: 'Sam',
                    email: 'sam@example.com',
                    avatar: '',
                    role: 'admin',
                    is_owner: false,
                    created_at: '2026-12-01T10:00:00Z',
                }}
                onClose={vi.fn()}
                onConfirm={vi.fn()}
            />,
        );

        expect(screen.getByRole('dialog')).toHaveTextContent(
            'Webhooks they added keep running. Check them under Webhooks.',
        );
    });
});
