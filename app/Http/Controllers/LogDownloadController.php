<?php

namespace App\Http\Controllers;

use App\Logs\LogReader;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a log file to the signed-in administrator.
 *
 * The logs folder is not served, and this route sits behind authentication. Only a file that the log reader lists can
 * be asked for, so a name can never reach another file.
 */
class LogDownloadController extends Controller
{
    public function __construct(private readonly LogReader $logs) {}

    /**
     * Download the log file as plain text.
     */
    public function __invoke(string $file): StreamedResponse
    {
        $logFile = $this->logs->find($file);

        abort_if($logFile === null, 404);

        return $this->logs->download($logFile);
    }
}
