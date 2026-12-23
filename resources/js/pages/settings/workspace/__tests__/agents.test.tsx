import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import ConnectedAgents from '../agents';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { delete: vi.fn() },
    usePage: () => ({ props: {} }),
}));

vi.mock('@/components/common/confirm-dialog', () => ({
    useConfirm: () => vi.fn(),
}));

const agent = (overrides = {}) => ({
    id: 'g1',
    agent_name: 'Claude Desktop',
    user: { id: 'u1', name: 'Ada Lovelace', email: 'ada@example.com' },
    access: 'read_only',
    connected_at: '2026-12-01T10:00:00Z',
    last_used_at: null,
    ...overrides,
});

describe('ConnectedAgents page', () => {
    it('renders rows with access and last used, and Never for null', () => {
        render(
            <ConnectedAgents
                agents={[
                    agent(),
                    agent({
                        id: 'g2',
                        agent_name: 'Cursor',
                        access: 'full',
                        last_used_at: '2026-12-10T10:00:00Z',
                    }),
                ]}
                canManage
                mcpUrl="https://example.com/mcp"
            />,
        );

        expect(screen.getByText('Claude Desktop')).toBeTruthy();
        expect(screen.getByText('Cursor')).toBeTruthy();
        expect(screen.getByText('Read only')).toBeTruthy();
        expect(screen.getByText('Read & write')).toBeTruthy();
        expect(screen.getByText('Never')).toBeTruthy();
        expect(screen.getAllByText(/ada@example.com/).length).toBe(2);
    });

    it('empty state links to the MCP page', () => {
        render(
            <ConnectedAgents
                agents={[]}
                canManage={false}
                mcpUrl="https://example.com/mcp"
            />,
        );

        const link = screen.getByRole('link', { name: /mcp/i });
        expect(link.getAttribute('href')).toBe('https://example.com/mcp');
    });
});
