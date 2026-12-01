<?php

namespace App\Backup;

use App\Models\Connection;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The lock that makes one connection's backups and recovery run one at a time.
 *
 * Whoever holds it is the only writer for that connection's database rows and archive directory. Because every
 * writer takes it, recovery can treat anything it finds while holding it as the leftovers of a writer that is gone:
 * if a writer were active, the lock would be held. It is a shared, database-backed lock, so it holds across the
 * web server, the scheduler and every queue worker. Connections do not block each other.
 *
 * The lease outlasts any realistic backup, so it does not lapse under an active writer. If a writer dies holding
 * it, the lease ends by itself and recovery can proceed.
 */
final class BackupLock
{
    /**
     * How long a holder keeps the lock without releasing it, in seconds.
     */
    public const LEASE_SECONDS = 600;

    /**
     * Get the lock for a connection. Nothing is held until it is acquired.
     */
    public function for(Connection $connection): Lock
    {
        return Cache::lock("backup:connection:{$connection->uuid}", self::LEASE_SECONDS);
    }
}
