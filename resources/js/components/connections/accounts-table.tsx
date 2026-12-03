import {
    LinkIcon,
    MoreHorizontalIcon,
    SlidersHorizontalIcon,
    PlugZapIcon,
    PlusIcon,
    RefreshCwIcon,
    Trash2Icon,
    UnplugIcon,
} from 'lucide-react';

import { BackUpNowButton } from '@/components/back-up-now-button';
import { AccountName } from '@/components/provider';
import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';
import type { Media } from '@/types/anicpy';
import type { ConnectionRow, ConnectionStatus } from '@/types/connections';

const statuses: Record<ConnectionStatus, { label: string; variant: 'success' | 'warning' | 'secondary' }> = {
    connected: { label: 'Connected', variant: 'success' },
    reauthorization_required: { label: 'Reauthorization required', variant: 'warning' },
    disconnected: { label: 'Disconnected', variant: 'secondary' },
};

const mediaLabels: Record<Media, string> = { anime: 'Anime', manga: 'Manga' };

interface Props {
    accounts: ConnectionRow[];
    onEdit: (account: ConnectionRow) => void;
    onReconnect: (account: ConnectionRow) => void;
    onDisconnect: (account: ConnectionRow) => void;
    onRemove: (account: ConnectionRow) => void;
    onAdd: () => void;
}

export function AccountsTable({ accounts, onEdit, onReconnect, onDisconnect, onRemove, onAdd }: Props) {
    if (accounts.length === 0) {
        return (
            <Empty className="border border-dashed">
                <EmptyHeader>
                    <EmptyMedia variant="icon">
                        <UnplugIcon />
                    </EmptyMedia>
                    <EmptyTitle>No accounts yet</EmptyTitle>
                    <EmptyDescription>Connect an anime provider account to start backing it up.</EmptyDescription>
                </EmptyHeader>
                <EmptyContent>
                    <Button onClick={onAdd}>
                        <PlusIcon data-icon="inline-start" />
                        Add account
                    </Button>
                </EmptyContent>
            </Empty>
        );
    }

    return (
        <div className="overflow-hidden rounded-xl border bg-card shadow-xs">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Account</TableHead>
                        <TableHead>Status</TableHead>
                        <TableHead>Schedule</TableHead>
                        <TableHead className="text-right">
                            <span className="sr-only">Actions</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {accounts.map((account) => {
                        const connected = account.status === 'connected';
                        const status = statuses[account.status];

                        return (
                            <TableRow key={account.id}>
                                <TableCell className="align-top">
                                    <div className="flex flex-col gap-2">
                                        <AccountName account={account} />
                                        {account.lists.length > 1 && (
                                            <div className="flex flex-wrap gap-1">
                                                {account.lists.map((media) => (
                                                    <Badge key={media} variant="outline">
                                                        {mediaLabels[media]}
                                                    </Badge>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </TableCell>

                                <TableCell className="align-top whitespace-normal">
                                    <div className="flex max-w-xs flex-col items-start gap-1.5">
                                        <Badge variant={status.variant}>{status.label}</Badge>
                                        {account.healthDetail && (
                                            <p
                                                className={cn(
                                                    'text-xs',
                                                    account.needsAttention
                                                        ? 'text-destructive'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                {account.healthDetail}
                                            </p>
                                        )}
                                    </div>
                                </TableCell>

                                <TableCell className="align-top whitespace-normal">
                                    <div className="flex flex-col gap-0.5 text-sm">
                                        <span>
                                            {account.schedule === 'manual'
                                                ? account.scheduleLabel
                                                : `${account.scheduleLabel} · ${account.scheduleTime} ${account.timezone}`}
                                        </span>
                                        <span className="text-xs text-muted-foreground">{account.retention}</span>
                                        {connected && account.nextBackup && (
                                            <span className="text-xs text-muted-foreground">
                                                Next backup <Time value={account.nextBackup} />
                                            </span>
                                        )}
                                    </div>
                                </TableCell>

                                <TableCell className="align-top">
                                    <div className="flex items-center justify-end gap-2">
                                        {connected ? (
                                            <BackUpNowButton connectionId={account.id} />
                                        ) : (
                                            <Button onClick={() => onReconnect(account)}>
                                                <LinkIcon data-icon="inline-start" />
                                                Reconnect
                                            </Button>
                                        )}

                                        <DropdownMenu>
                                            <DropdownMenuTrigger
                                                render={<Button variant="ghost" size="icon" />}
                                                aria-label={`Actions for ${account.username}`}
                                            >
                                                <MoreHorizontalIcon />
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end" className="w-56">
                                                <DropdownMenuGroup>
                                                    <DropdownMenuItem onClick={() => onEdit(account)}>
                                                        <SlidersHorizontalIcon />
                                                        Options
                                                    </DropdownMenuItem>
                                                    {connected && (
                                                        <DropdownMenuItem onClick={() => onReconnect(account)}>
                                                            <RefreshCwIcon />
                                                            Reconnect
                                                        </DropdownMenuItem>
                                                    )}
                                                </DropdownMenuGroup>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuGroup>
                                                    {account.status !== 'disconnected' && (
                                                        <DropdownMenuItem
                                                            variant="destructive"
                                                            onClick={() => onDisconnect(account)}
                                                        >
                                                            <PlugZapIcon />
                                                            Disconnect
                                                        </DropdownMenuItem>
                                                    )}
                                                    <DropdownMenuItem
                                                        variant="destructive"
                                                        onClick={() => onRemove(account)}
                                                    >
                                                        <Trash2Icon />
                                                        {account.status === 'disconnected'
                                                            ? 'Remove'
                                                            : 'Disconnect & Remove'}
                                                    </DropdownMenuItem>
                                                </DropdownMenuGroup>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </div>
                                </TableCell>
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        </div>
    );
}
