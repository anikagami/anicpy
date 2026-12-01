<?php

namespace App\Integrations\Anica;

use App\Enums\BackupSchedule;
use App\Integrations\Contracts\CredentialSupplier;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Models\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reports to Anica how the latest backup of an account went and how often the account is backed up.
 *
 * Only two facts leave the installation: whether the attempt worked and the schedule's interval. Anica stamps a
 * report with the time it arrives, so none is sent. The request authenticates with the account's own token and needs
 * its `anicpy:status` scope, which an account authorized before that scope was asked for does not have until it is
 * connected again. Nothing is sent for such an account.
 *
 * A report is only ever dropped or retried, never an error of a backup: what may pass (no connection, Anica busy or
 * failing) is raised as StatusReportDelayed so the caller can try again, and what a retry cannot change (the token is
 * refused, the scope is missing, the request is invalid) ends the report quietly. The token is never logged.
 */
final readonly class AnicaStatusReporter
{
    /**
     * Seconds to wait for a connection to Anica.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response.
     */
    private const TIMEOUT = 15;

    /**
     * The longest wait Anica can ask for that is honored, in seconds.
     */
    private const MAX_RETRY_AFTER = 900;

    public function __construct(
        private AnicaSettings $settings,
        private CredentialSupplier $credentials,
    ) {}

    /**
     * Determine whether the account's stored credentials were granted the scope that reporting needs.
     */
    public function canReport(Connection $connection): bool
    {
        return in_array(AnicaAuthentication::STATUS_SCOPE, $connection->credential->scopes ?? [], true);
    }

    /**
     * Report the outcome of a backup attempt and the schedule the account is on.
     *
     * @throws StatusReportDelayed When Anica could not be reached or answered that it is busy or failing.
     */
    public function report(Connection $connection, bool $succeeded, BackupSchedule $schedule): void
    {
        try {
            $url = $this->settings->apiEndpoint('anicpy/status');
            $credentials = $this->credentials->usableCredentials($connection);
        } catch (ReauthorizationRequiredException) {
            return;
        } catch (ProviderException) {
            throw new StatusReportDelayed;
        }

        if (! in_array(AnicaAuthentication::STATUS_SCOPE, $credentials->scopes ?? [], true)) {
            return;
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($credentials->token)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->post($url, ['status' => $succeeded ? 'success' : 'failed', 'interval' => $this->interval($schedule)]);
        } catch (ConnectionException) {
            throw new StatusReportDelayed;
        }

        $this->check($response, $connection);
    }

    /**
     * @throws StatusReportDelayed
     */
    private function check(Response $response, Connection $connection): void
    {
        if ($response->successful()) {
            return;
        }

        if ($response->status() === 429) {
            throw new StatusReportDelayed($this->retryAfter($response));
        }

        if ($response->status() >= 500) {
            throw new StatusReportDelayed;
        }

        Log::warning('Anica did not accept the backup status report.', ['connection' => $connection->uuid, 'status' => $response->status()]);
    }

    private function retryAfter(Response $response): ?int
    {
        $header = trim($response->header('Retry-After'));

        return ctype_digit($header) ? min(max((int) $header, 1), self::MAX_RETRY_AFTER) : null;
    }

    private function interval(BackupSchedule $schedule): string
    {
        return match ($schedule) {
            BackupSchedule::Manual => 'manual',
            BackupSchedule::Weekly => 'weekly',
            BackupSchedule::EveryTwoWeeks => 'biweekly',
            BackupSchedule::Monthly => 'monthly',
        };
    }
}
