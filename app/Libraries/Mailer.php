<?php

namespace App\Libraries;

use CodeIgniter\Email\Email;

/**
 * Thin wrapper around the framework mailer.
 *
 * All outgoing mail of the application goes through here so that the sender
 * address, the HTML envelope and the failure handling stay in one place.
 * The transport itself is configured in `Config\Email` (env: `email.*`).
 */
class Mailer
{
    public function __construct(private readonly Email $email)
    {
    }

    /**
     * Sends a message to the site administrator (cron reports, failures).
     */
    public function toAdmin(string $subject, string $message): bool
    {
        return $this->send(config('Jar')->adminEmail, $subject, $message);
    }

    /**
     * Sends a message to a subscriber or to somebody requesting a
     * subscription management link.
     */
    public function to(string $recipient, string $subject, string $message): bool
    {
        return $this->send($recipient, $subject, $message);
    }

    private function send(string $recipient, string $subject, string $message): bool
    {
        [$fromAddress, $fromName] = $this->parseAddress(config('Jar')->fromEmail);

        $this->email->clear(true);
        $this->email->setFrom($fromAddress, $fromName);
        $this->email->setTo($recipient);
        $this->email->setSubject($subject);
        $this->email->setMessage($this->wrap($subject, $message));

        if (! $this->email->send(false)) {
            log_message('error', 'Mail to {recipient} failed: {debug}', [
                'recipient' => $recipient,
                'debug'     => strip_tags($this->email->printDebugger(['headers'])),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Wraps a message body into the HTML envelope used by the newsletter.
     *
     * Line breaks are turned into `<br>`: in HTML they are white space, so the
     * plain-text reports (the nightly harvest report, the import and journal
     * output) used to arrive as one long line in the mail clients. The
     * message keeps any HTML it already carries (the subscriber notifications
     * are built from markup), which `nl2br` leaves alone.
     */
    private function wrap(string $subject, string $message): string
    {
        return '<html><head><title>' . $subject . '</title></head>'
            . '<body><div>' . nl2br($message, false) . '</div></body></html>';
    }

    /**
     * Splits `Name <address>` into the address and the name.
     *
     * @return array{0: string, 1: string}
     */
    private function parseAddress(string $from): array
    {
        if (preg_match('/<([^>]+)>/', $from, $matches)) {
            return [trim($matches[1]), trim(str_replace($matches[0], '', $from))];
        }

        return [trim($from), ''];
    }
}
