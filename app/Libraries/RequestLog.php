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
     * @param string|null $path log file to use instead of today's file (tests)
     */
    public function __construct(private readonly ?string $path = null)
    {
    }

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
     * Today's searches as an HTML table, for the report mail.
     *
     * The mail is HTML: a plain text list there turns into one long block, so
     * the report mail gets a real table. The command line output keeps using
     * todayContents().
     */
    public function todayTable(): string
    {
        $path = $this->todayPath();
        $rows = [];

        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                // "2027-01-02 00:03:48 - title=uab limit=40"
                [$time, $request] = array_pad(explode(' - ', $line, 2), 2, '');

                $rows[] = '<tr>'
                    . '<td style="padding: 2px 8px; white-space: nowrap;">' . $this->escape($time) . '</td>'
                    . '<td style="padding: 2px 8px;">' . $this->escape($request) . '</td>'
                    . '</tr>';
            }
        }

        if ($rows === []) {
            return 'No user searches today.';
        }

        // No line breaks inside the table: the mailer turns them into <br>.
        return "This is what the users have been searching for today:\n\n"
            . '<table border="1" cellspacing="0" cellpadding="4" '
            . 'style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif; font-size: 13px;">'
            . '<thead><tr><th align="left">Laikas</th><th align="left">Užklausa</th></tr></thead>'
            . '<tbody>' . implode('', $rows) . '</tbody>'
            . '</table>';
    }

    /**
     * Absolute path of today's log file.
     */
    public function todayPath(): string
    {
        return $this->path ?? WRITEPATH . 'logs/' . date('Y-m-d') . '.log';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
