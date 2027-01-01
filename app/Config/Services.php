<?php

namespace Config;

use App\Libraries\Mailer;
use App\Libraries\NotificationService;
use App\Libraries\SubscriptionService;
use App\Models\PersonModel;
use App\Models\SubscriptionModel;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /**
     * Mailer used for every outgoing message.
     */
    public static function jarMailer(bool $getShared = true): Mailer
    {
        if ($getShared) {
            return static::getSharedInstance('jarMailer');
        }

        return new Mailer(static::email(null, null, null));
    }

    /**
     * Queueing and delivery of subscriber notifications.
     */
    public static function notifications(bool $getShared = true): NotificationService
    {
        if ($getShared) {
            return static::getSharedInstance('notifications');
        }

        return new NotificationService(static::database(null, false)->connect());
    }

    /**
     * Subscription limits, management key and management session.
     */
    public static function subscriptions(bool $getShared = true): SubscriptionService
    {
        if ($getShared) {
            return static::getSharedInstance('subscriptions');
        }

        $db = static::database(null, false)->connect();

        return new SubscriptionService(
            new SubscriptionModel($db),
            new PersonModel($db),
            config('Jar')
        );
    }
}
