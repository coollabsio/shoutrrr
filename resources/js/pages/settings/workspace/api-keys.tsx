import { Head, router } from '@inertiajs/react';

import ApiKeysController from '@/actions/App/Http/Controllers/Settings/ApiKeysController';
import WorkspaceSettingsController from '@/actions/App/Http/Controllers/Settings/WorkspaceSettingsController';
import { useConfirm } from '@/components/common/confirm-dialog';
import CreateApiKeyDialog from '@/components/settings/create-api-key-dialog';
import { SecretReveal } from '@/components/settings/secret-reveal';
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
import { KeyRound, MoreHorizontal } from '@/components/ui/icons';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useFlashedSecret } from '@/hooks/use-flashed-secret';
import { dayjs } from '@/lib/datetime/dayjs';

type ApiKey = {
    id: string;
    name: string;
    last_four: string | null;
    scope: 'read' | 'write';
    last_used_at: string | null;
    expires_at: string | null;
    created_at: string;
};

type Props = {
    apiKeys: ApiKey[];
};

function expiryMeta(iso: string | null): { text: string; expired: boolean } {
    if (!iso) {
        return { text: 'Never expires', expired: false };
    }
    const date = dayjs(iso);
    const expired = date.isBefore(dayjs());
    return {
        text: `${expired ? 'Expired' : 'Expires'} ${date.format('MMM D, YYYY')}`,
        expired,
    };
}

export default function ApiKeys({ apiKeys }: Props) {
    const newKey = useFlashedSecret('plainTextApiKey');
    const confirm = useConfirm();

    async function revokeKey(key: ApiKey) {
        const confirmed = await confirm({
            title: `Revoke “${key.name}”?`,
            description:
                'Anything using this key loses access immediately. This cannot be undone. Webhooks it added keep running. Check them under Webhooks.',
            actionLabel: 'Revoke key',
            destructive: true,
        });

        if (confirmed) {
            router.delete(ApiKeysController.destroy(key.id).url, {
                preserveScroll: true,
            });
        }
    }

    return (
        <>
            <Head title="API keys" />

            <div className="space-y-6">
                {newKey && (
                    <SecretReveal
                        title="API key created"
                        description="Copy it now and store it somewhere safe — this is the only time you'll see the full key."
                        value={newKey}
                        label="New API key"
                    />
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>API keys</CardTitle>
                        <CardDescription>
                            Call the Shoutrrr API from scripts, cron jobs, and
                            integrations. Each key acts on this workspace only.
                        </CardDescription>
                        {apiKeys.length > 0 && (
                            <CardAction>
                                <CreateApiKeyDialog />
                            </CardAction>
                        )}
                    </CardHeader>
                    <CardContent>
                        {apiKeys.length === 0 ? (
                            <Empty className="border border-dashed">
                                <EmptyHeader>
                                    <EmptyMedia variant="icon">
                                        <KeyRound />
                                    </EmptyMedia>
                                    <EmptyTitle>No API keys yet</EmptyTitle>
                                    <EmptyDescription>
                                        Create your first key to start calling
                                        the API.
                                    </EmptyDescription>
                                </EmptyHeader>
                                <EmptyContent>
                                    <CreateApiKeyDialog />
                                </EmptyContent>
                            </Empty>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Name</TableHead>
                                        <TableHead>Access</TableHead>
                                        <TableHead>Last used</TableHead>
                                        <TableHead className="w-0 text-right">
                                            <span className="sr-only">
                                                Actions
                                            </span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {apiKeys.map((key) => {
                                        const expiry = expiryMeta(
                                            key.expires_at,
                                        );

                                        return (
                                            <TableRow key={key.id}>
                                                <TableCell>
                                                    <div className="flex items-center gap-2 font-medium">
                                                        <span className="truncate">
                                                            {key.name}
                                                        </span>
                                                        {key.last_four && (
                                                            <span className="font-mono text-xs text-muted-foreground">
                                                                ••••
                                                                {key.last_four}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="text-xs text-muted-foreground">
                                                        Created{' '}
                                                        {dayjs(
                                                            key.created_at,
                                                        ).format('MMM D, YYYY')}
                                                        <span aria-hidden>
                                                            {' · '}
                                                        </span>
                                                        <span
                                                            className={
                                                                expiry.expired
                                                                    ? 'text-destructive'
                                                                    : undefined
                                                            }
                                                        >
                                                            {expiry.text}
                                                        </span>
                                                    </p>
                                                </TableCell>
                                                <TableCell>
                                                    {key.scope === 'write' ? (
                                                        <Badge>
                                                            Read &amp; write
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="secondary">
                                                            Read
                                                        </Badge>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-sm text-muted-foreground">
                                                    {key.last_used_at
                                                        ? dayjs(
                                                              key.last_used_at,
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
                                                                    aria-label={`Actions for ${key.name}`}
                                                                />
                                                            }
                                                        >
                                                            <MoreHorizontal className="size-4" />
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            <DropdownMenuItem
                                                                variant="destructive"
                                                                onClick={() =>
                                                                    revokeKey(
                                                                        key,
                                                                    )
                                                                }
                                                            >
                                                                Revoke key
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

ApiKeys.layout = {
    breadcrumbs: [
        {
            title: 'Workspace settings',
            href: WorkspaceSettingsController.showOverview().url,
        },
        {
            title: 'API keys',
            href: ApiKeysController.index().url,
        },
    ],
};
