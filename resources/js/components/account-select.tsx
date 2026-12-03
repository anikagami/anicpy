import { UsersIcon } from 'lucide-react';

import { ProviderMark, providerName } from '@/components/provider';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import type { Provider } from '@/types/anicpy';

export interface AccountOption {
    id: string;
    label: string;
    name: string;
    provider: Provider;
}

interface Props {
    accounts: AccountOption[];
    value: string;
    onValueChange: (value: string) => void;
    /** An extra first choice that stands for every account. */
    all?: { value: string; label: string };
    className?: string;
}

/** A select of accounts: each with its provider's logo, its name, and the provider's name beside it. */
export function AccountSelect({ accounts, value, onValueChange, all, className }: Props) {
    const items = [
        ...(all ? [{ value: all.value, label: all.label }] : []),
        ...accounts.map((a) => ({ value: a.id, label: a.label })),
    ];

    function shown(id: string) {
        const account = accounts.find((candidate) => candidate.id === id);

        if (!account) {
            return (
                <span className="flex items-center gap-2">
                    <UsersIcon className="size-5 text-muted-foreground" />
                    {all?.label}
                </span>
            );
        }

        return (
            <span className="flex min-w-0 items-center gap-2">
                <ProviderMark provider={account.provider} />
                <span className="truncate font-medium">{account.name}</span>
                <span className="text-muted-foreground">{providerName(account.provider)}</span>
            </span>
        );
    }

    return (
        <Select items={items} value={value} onValueChange={(next) => next !== null && onValueChange(next)}>
            <SelectTrigger className={cn('min-w-64', className)} aria-label="Account">
                <SelectValue>{(id: string) => shown(id)}</SelectValue>
            </SelectTrigger>
            <SelectContent>
                <SelectGroup>
                    {all && (
                        <SelectItem value={all.value}>
                            <UsersIcon className="size-5 text-muted-foreground" />
                            {all.label}
                        </SelectItem>
                    )}
                    {accounts.map((account) => (
                        <SelectItem key={account.id} value={account.id}>
                            <ProviderMark provider={account.provider} />
                            <span className="font-medium">{account.name}</span>
                            <span className="text-muted-foreground">{providerName(account.provider)}</span>
                        </SelectItem>
                    ))}
                </SelectGroup>
            </SelectContent>
        </Select>
    );
}
