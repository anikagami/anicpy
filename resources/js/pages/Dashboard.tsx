import { Link } from '@inertiajs/react';
import { ArrowRightIcon, Link2Icon } from 'lucide-react';
import { useEffect, useState } from 'react';

import { AccountCard, NoAccounts } from '@/components/dashboard/account-card';
import { RecentActivity } from '@/components/dashboard/recent-activity';
import { StatCards } from '@/components/dashboard/stat-cards';
import { PageHeader } from '@/components/page-header';
import { useLivePolling } from '@/hooks/use-live-polling';
import { Button } from '@/components/ui/button';
import type { Account, Run, Scheduler, Stats } from '@/types/dashboard';

interface Props {
    stats: Stats;
    scheduler: Scheduler;
    accounts: Account[];
    recentRuns: Run[];
}

export default function Dashboard({ stats, scheduler, accounts, recentRuns }: Props) {
    // A queued backup has no run until a worker picks it up, so poll fast for a moment after asking for one.
    const [expecting, setExpecting] = useState(false);

    useEffect(() => {
        if (!expecting) {
            return;
        }

        const timer = setTimeout(() => setExpecting(false), 20_000);

        return () => clearTimeout(timer);
    }, [expecting]);

    useLivePolling({
        busy:
            expecting ||
            accounts.some((account) => account.health === 'backing_up') ||
            recentRuns.some((run) => run.status === 'running'),
        only: ['stats', 'scheduler', 'accounts', 'recentRuns'],
    });

    return (
        <>
            <PageHeader title="Dashboard" description="The state of every backed-up account." />

            <div className="flex flex-col gap-10">
                <StatCards stats={stats} scheduler={scheduler} />

                <section className="flex flex-col gap-4">
                    <div className="flex items-center justify-between gap-4">
                        <h2 className="text-lg font-semibold">Accounts</h2>
                        <Button variant="outline" render={<Link href="/connections" />} nativeButton={false}>
                            <Link2Icon data-icon="inline-start" />
                            Manage connections
                        </Button>
                    </div>

                    {accounts.length === 0 ? (
                        <NoAccounts />
                    ) : (
                        accounts.map((account) => (
                            <AccountCard key={account.id} account={account} onRequested={() => setExpecting(true)} />
                        ))
                    )}
                </section>

                <section className="flex flex-col gap-4">
                    <div className="flex items-center justify-between gap-4">
                        <h2 className="text-lg font-semibold">Recent activity</h2>
                        <Button variant="ghost" render={<Link href="/sync-history" />} nativeButton={false}>
                            All activity
                            <ArrowRightIcon data-icon="inline-end" />
                        </Button>
                    </div>

                    <RecentActivity runs={recentRuns} />
                </section>
            </div>
        </>
    );
}
