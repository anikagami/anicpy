<?php

namespace App\Livewire\Concerns;

use App\Backup\BackupQueue;
use App\Backup\ManualBackupLimit;
use App\Enums\BackupTrigger;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use Flux\Flux;

/**
 * Lets a page back up one connection on request.
 *
 * The page only queues the backup, exactly as the scheduler and `backup:run` do. The queue worker runs it through
 * the same job, so a manual backup follows the same rules and takes the same per-connection lock, and it completes
 * whether or not the browser stays open. A backup by hand is limited per list of an account, see ManualBackupLimit,
 * and queues the lists that are not limited.
 */
trait QueuesManualBackups
{
    /**
     * Queue a backup of the connection with the given UUID.
     */
    public function backUp(string $connection, ProviderRegistry $providers, ManualBackupLimit $limit, BackupQueue $queue): void
    {
        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            Flux::toast(text: __('That connection no longer exists.'), variant: 'danger');

            return;
        }

        $account = $providers->displayName($target->provider).' · '.$target->username;

        if (! $target->isConnected()) {
            Flux::toast(text: __(':account is not connected, so it cannot be backed up. Reconnect it first.', ['account' => $account]), variant: 'warning');

            return;
        }

        $refusal = $limit->refusal($target, $account);

        if ($refusal !== null) {
            Flux::toast(text: $refusal, variant: 'warning');

            return;
        }

        $queue->dispatch($target, BackupTrigger::Manual, limited: true);

        Flux::toast(text: __('Backup of :account queued.', ['account' => $account]), variant: 'success');
    }
}
