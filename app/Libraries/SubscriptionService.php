<?php

namespace App\Libraries;

use App\Models\PersonModel;
use App\Models\SubscriptionModel;
use Config\Jar;

/**
 * Subscription rules: limits, the management key and the management session.
 */
class SubscriptionService
{
    private const SESSION_KEY = 'subscription_management_email';

    public function __construct(
        private readonly SubscriptionModel $subscriptions,
        private readonly PersonModel $persons,
        private readonly Jar $config
    ) {
    }

    /**
     * Creates the subscription table on legacy databases.
     */
    public function ensureSchema(): void
    {
        $this->subscriptions->ensureSchema();
    }

    /**
     * Summary of the confirmed subscriptions of an e-mail address.
     *
     * @return array{count: int, maxedOut: bool, manageKey: string}
     */
    public function verifiedSummary(string $email): array
    {
        $verificationIds = $this->subscriptions->verifiedVerificationIds($email);
        $count           = count($verificationIds);

        if ($count === 0) {
            return ['count' => 0, 'maxedOut' => false, 'manageKey' => ''];
        }

        return [
            'count'     => $count,
            'maxedOut'  => ! $this->isUnlimited($email) && $count >= $this->config->subscriptionLimit,
            'manageKey' => substr(hash('sha256', implode('', $verificationIds)), 0, 30),
        ];
    }

    /**
     * Whether the address is exempt from the subscription limit.
     */
    public function isUnlimited(string $email): bool
    {
        return in_array($email, $this->config->unlimitedEmails(), true);
    }

    /**
     * Number of active legal persons of a legal form (shown when subscribing).
     */
    public function entityCountForForm(int $formCode): int
    {
        return $this->persons->activeCountByForm($formCode);
    }

    /**
     * E-mail address whose subscriptions are being managed in this session.
     */
    public function sessionEmail(): ?string
    {
        $email = session()->get(self::SESSION_KEY);

        return $email === null ? null : (string) $email;
    }

    /**
     * Remembers the address for the rest of the session, so the management
     * page can be reopened without the magic link.
     */
    public function remember(string $email): void
    {
        session()->set(self::SESSION_KEY, $email);
    }

    /**
     * URL of the subscription management page for an address.
     */
    public function manageUrl(string $email, string $manageKey): string
    {
        return site_url('manage.php') . '?email=' . urlencode($email) . '&key=' . $manageKey;
    }
}
