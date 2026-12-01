<?php

namespace App\Backup;

use App\Enums\BackupRunStatus;
use App\Enums\MediaType;
use App\Models\Connection;
use Carbon\CarbonImmutable;

/**
 * Limits how often an account can be backed up by hand.
 *
 * A list changes slowly, and many installations asking a provider for complete lists whenever someone presses a
 * button would put needless load on its API. So after a successful backup the next one by hand has to wait 24 hours,
 * counted from the last successful backup, whether that was a scheduled or a manual one. After a failed backup, of
 * any kind, the wait is only 5 minutes, which leaves room to try again once the cause is fixed without letting
 * anyone keep pressing the button while the provider is failing. When both apply the later time wins.
 *
 * The limit is counted for each list of the account on its own, so that backing up one list never uses up the other's
 * turn. An account can be backed up by hand while any list it backs up can be, and then only the lists that can be
 * are queued.
 *
 * The limit only covers backups somebody asks for. The scheduler, which is never more frequent than weekly, and the
 * first backup after an account is authorized are not limited.
 */
final class ManualBackupLimit
{
    /**
     * How many hours must pass after a successful backup before the next one can be requested by hand.
     */
    public const HOURS = 24;

    /**
     * How many minutes must pass after a failed backup before another can be requested by hand.
     */
    public const MINUTES_AFTER_FAILURE = 5;

    public function __construct(private readonly BackupSettings $settings) {}

    /**
     * Get when the account can next be backed up by hand, or null when it can be backed up now.
     *
     * @param  MediaType|null  $type  The one list to ask about, or null for the account, which can be backed up as soon as
     *                                any list it backs up can be.
     */
    public function availableAt(Connection $connection, ?MediaType $type = null): ?CarbonImmutable
    {
        return $this->block($connection, $type)[0];
    }

    /**
     * Get the reason a backup by hand is refused, as shown to the administrator, or null when it is allowed.
     *
     * @param  string  $account  How the account is named in the message.
     */
    public function refusal(Connection $connection, string $account, ?MediaType $type = null): ?string
    {
        [$available, $failed] = $this->block($connection, $type);

        if ($available === null) {
            return null;
        }

        $time = $available->setTimezone($this->settings->timezone())->format('M j, Y H:i T');

        return $failed
            ? __('The last backup of :account failed. Backups by hand are paused for :minutes minutes after a failure, so the next one is available at :time.', [
                'account' => $account,
                'minutes' => self::MINUTES_AFTER_FAILURE,
                'time' => $time,
            ])
            : __('Backups of :account by hand are limited to one every :hours hours. The next one is available at :time.', [
                'account' => $account,
                'hours' => self::HOURS,
                'time' => $time,
            ]);
    }

    /**
     * Get the time a list, or the account, is blocked until, and whether a recent failure is what blocks it.
     *
     * The account is blocked until the earliest time any of the lists it backs up is free, and not at all when one is.
     *
     * @return array{0: CarbonImmutable|null, 1: bool}
     */
    private function block(Connection $connection, ?MediaType $type): array
    {
        $types = $type === null ? $connection->enabledMediaTypes() : [$type];
        $blocks = [];

        foreach ($types as $listType) {
            $block = $this->blockOfList($connection, $listType);

            if ($block[0] === null) {
                return [null, false];
            }

            $blocks[] = $block;
        }

        usort($blocks, fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        return $blocks[0] ?? [null, false];
    }

    /**
     * @return array{0: CarbonImmutable|null, 1: bool}
     */
    private function blockOfList(Connection $connection, MediaType $type): array
    {
        $lastSynced = $connection->lists()->where('media_type', $type)->first()?->last_synced_at;

        $afterSuccess = $lastSynced === null
            ? null
            : CarbonImmutable::instance($lastSynced)->addHours(self::HOURS);

        $failure = $connection->backupRuns()
            ->where('media_type', $type)
            ->where('status', BackupRunStatus::Failed)
            ->latest('started_at')
            ->first(['started_at', 'finished_at']);

        $afterFailure = $failure === null
            ? null
            : CarbonImmutable::instance($failure->finished_at ?? $failure->started_at)->addMinutes(self::MINUTES_AFTER_FAILURE);

        $afterSuccess = $afterSuccess?->isFuture() ? $afterSuccess : null;
        $afterFailure = $afterFailure?->isFuture() ? $afterFailure : null;

        if ($afterFailure !== null && ($afterSuccess === null || $afterFailure->greaterThan($afterSuccess))) {
            return [$afterFailure, true];
        }

        return [$afterSuccess, false];
    }
}
