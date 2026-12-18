import { Head, router } from '@inertiajs/react';

import ConnectedAgentsController from '@/actions/App/Http/Controllers/Settings/ConnectedAgentsController';
import WorkspaceSettingsController from '@/actions/App/Http/Controllers/Settings/WorkspaceSettingsController';
import { useConfirm } from '@/components/common/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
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
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Bot, MoreHorizontal } from '@/components/ui/icons';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { dayjs } from '@/lib/datetime/dayjs';

type Agent = {
    id: string;
    agent_name: string;
    user: { id: string; name: string; email: string };
    access: string;
    connected_at: string;
    last_used_at: string | null;
};

type Props = {
    agents: Agent[];
    canManage: boolean;
    mcpUrl: string;
};

export default function ConnectedAgents({ agents, canManage, mcpUrl }: Props) {
    const confirm = useConfirm();

    async function disconnect(agent: Agent) {
        const confirmed = await confirm({
            title: `Disconnect “${agent.agent_name}”?`,
            description:
                'This agent loses access to this workspace immediately. It can be connected again later. Webhooks it added keep running. Check them under Webhooks.',
            actionLabel: 'Disconnect',
            destructive: true,
        });

        if (confirmed) {
            router.delete(ConnectedAgentsController.destroy(agent.id).url, {
                preserveScroll: true,
            });
        }
    }

    return (
        <>
            <Head title="Connected agents" />

            <Card>
                <CardHeader>
                    <CardTitle>Connected agents</CardTitle>
                    <CardDescription>
                        AI agents that were given access to this workspace over
                        MCP.{' '}
                        {canManage
                            ? 'You can see every connection and disconnect any of them.'
                            : 'You can see and disconnect the ones you connected.'}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {agents.length === 0 ? (
                        <Empty className="border border-dashed">
                            <EmptyHeader>
                                <EmptyMedia variant="icon">
                                    <Bot />
                                </EmptyMedia>
                                <EmptyTitle>No agents connected</EmptyTitle>
                                <EmptyDescription>
                                    Point an MCP client at{' '}
                                    <a
                                        href={mcpUrl}
                                        className="font-mono underline underline-offset-4"
                                    >
                                        {mcpUrl}
                                    </a>{' '}
                                    (the Shoutrrr MCP endpoint) and approve the
                                    connection to see it here.
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Agent</TableHead>
                                    <TableHead>Access</TableHead>
                                    <TableHead>Last used</TableHead>
                                    <TableHead className="w-0 text-right">
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {agents.map((agent) => (
                                    <TableRow key={agent.id}>
                                        <TableCell>
                                            <div className="font-medium">
                                                {agent.agent_name}
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                Connected{' '}
                                                {dayjs(
                                                    agent.connected_at,
                                                ).format('MMM D, YYYY')}
                                                {canManage && (
                                                    <>
                                                        <span aria-hidden>
                                                            {' · '}
                                                        </span>
                                                        by {agent.user.name} (
                                                        {agent.user.email})
                                                    </>
                                                )}
                                            </p>
                                        </TableCell>
                                        <TableCell>
                                            {agent.access === 'full' ? (
                                                <Badge>Read &amp; write</Badge>
                                            ) : (
                                                <Badge variant="secondary">
                                                    Read only
                                                </Badge>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-sm text-muted-foreground">
                                            {agent.last_used_at
                                                ? dayjs(
                                                      agent.last_used_at,
                                                  ).fromNow()
                                                : 'Never'}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <DropdownMenu>
                                                <DropdownMenuTrigger
                                                    render={
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            aria-label={`Actions for ${agent.agent_name}`}
                                                        />
                                                    }
                                                >
                                                    <MoreHorizontal className="size-4" />
                                                </DropdownMenuTrigger>
                                                <DropdownMenuContent align="end">
                                                    <DropdownMenuItem
                                                        variant="destructive"
                                                        onClick={() =>
                                                            disconnect(agent)
                                                        }
                                                    >
                                                        Disconnect
                                                    </DropdownMenuItem>
                                                </DropdownMenuContent>
                                            </DropdownMenu>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </>
    );
}

ConnectedAgents.layout = {
    breadcrumbs: [
        {
            title: 'Workspace settings',
            href: WorkspaceSettingsController.showOverview().url,
        },
        {
            title: 'Connected agents',
            href: ConnectedAgentsController.index().url,
        },
    ],
};
