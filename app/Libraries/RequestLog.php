<?php

namespace App\Libraries;

/**
 * Daily log of the searches the users performed.
 *
 * The log is a plain text file per day in `writable/logs/`; the scraper report
 * mails it to the administrator so that the daily usage is visible.
 */
class RequestLog
{
    /**
     * Appends one search request to today's log file.
     *
     * @param array<string, mixed> $request
     */
    public function log(array $request): void
    {
        $line = date('Y-m-d H:i:s') . ' - ';

        foreach ($request as $key => $value) {
            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }

            $line .= $key . '=' . $value . ' ';
        }

        file_put_contents($this->todayPath(), rtrim($line) . PHP_EOL, FILE_APPEND);
    }

    /**
     * Contents of today's log file, prepared for the report mail.
     */
    public function todayContents(): string
    {
        $path = $this->todayPath();

        if (! is_file($path)) {
            return 'No user searches today.';
        }

        return "This is what the users have been searching for today:\n\n" . file_get_contents($path);
    }

    /**
     * Absolute path of today's log file.
     */
    public function todayPath(): string
    {
        return WRITEPATH . 'logs/' . date('Y-m-d') . '.log';
    }
}
