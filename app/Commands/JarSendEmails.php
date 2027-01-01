<?php

namespace App\Commands;

use App\Libraries\NotificationService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Sends one batch of pending subscriber notifications.
 *
 * Replaces data/sendEmails.php; the supplied crontab runs it every five
 * minutes so that messages left over from a previous batch still go out.
 */
class JarSendEmails extends BaseCommand
{
    protected $group       = 'JAR';
    protected $name        = 'jar:send-emails';
    protected $description = 'Sends a batch of queued subscriber notifications.';
    protected $usage       = 'jar:send-emails';

    public function run(array $params)
    {
        $lock = fopen(WRITEPATH . 'email-sender.lock', 'c');

        if ($lock === false) {
            CLI::error('Could not open the email sender lock file.');

            return EXIT_ERROR;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('The email sender is already running; skipping this invocation.');

            return EXIT_SUCCESS;
        }

        try {
            $config        = config('Jar');
            $notifications = service('notifications');
            $mailer        = service('jarMailer');

            $notifications->ensureSchema();

            $result = $notifications->sendPendingBatch(
                static fn (string $email, string $subject, string $content): bool => $mailer->to($email, $subject, $content),
                $config->emailSendBatchLimit,
                $config->subscriptionEmailDailyLimit
            );

            if ($result['failed'] > 0) {
                $mailer->toAdmin(
                    'Failed to send emails',
                    'Failed to send ' . $result['failed'] . ' of ' . $result['attempted']
                        . ' attempted emails; unsent messages remain queued.'
                );
            }

            CLI::write(
                'Email batch complete: sent ' . $result['sent'] . ', failed ' . $result['failed']
                    . ', attempted ' . $result['attempted'] . '.'
            );
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return EXIT_SUCCESS;
    }
}
