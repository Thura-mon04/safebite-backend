<?php

namespace App\Console\Commands;

use App\Services\ReminderDeliveryService;
use App\Services\ReminderSubscriptionStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunReminderNotifications extends Command
{
    protected $signature = 'reminders:run';

    protected $description = 'Send due SafeBite intake reminders.';

    public function __construct(
        private readonly ReminderSubscriptionStore $subscriptions,
        private readonly ReminderDeliveryService $delivery,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $lock = Cache::store('redis')->lock('safebite:reminders:runner', 3600);

        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            $this->enqueueDueReminders();
            $this->deliverQueuedReminders();
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function enqueueDueReminders(): void
    {
        $now = CarbonImmutable::now('UTC');

        foreach ($this->subscriptions->subscriptionIds() as $id) {
            $subscription = $this->subscriptions->findById($id);

            if ($subscription === null) {
                $this->subscriptions->removeExpiredSubscriptionId($id);

                continue;
            }

            if (! $subscription['enabled'] || $subscription['verification_status'] !== 'verified') {
                continue;
            }

            $localNow = $now->setTimezone($subscription['timezone']);

            if ($localNow->format('H:i:s') < '12:00:00') {
                continue;
            }

            $enabledAt = CarbonImmutable::parse($subscription['enabled_at'], 'UTC')->setTimezone($subscription['timezone']);
            $enabledBeforeNoonToday = $enabledAt->toDateString() < $localNow->toDateString()
                || ($enabledAt->toDateString() === $localNow->toDateString() && $enabledAt->format('H:i:s') <= '12:00:00');

            if (! $enabledBeforeNoonToday) {
                continue;
            }

            $localDate = $localNow->toDateString();

            if ($subscription['last_logged_local_date'] === $localDate || $subscription['last_reminded_local_date'] === $localDate) {
                continue;
            }

            $this->subscriptions->queueReminder($id, $localDate, $now->timestamp);
        }
    }

    private function deliverQueuedReminders(): void
    {
        $now = CarbonImmutable::now('UTC');

        foreach ($this->subscriptions->dueDeliveryKeys($now->timestamp) as $eventKey) {
            $event = $this->subscriptions->claimDelivery($eventKey);

            if ($event === null) {
                continue;
            }

            $subscription = $this->subscriptions->findById((string) $event['subscription_id']);

            if ($subscription === null || ! $subscription['enabled'] || $subscription['verification_status'] !== 'verified') {
                $this->subscriptions->finishDelivery($eventKey, $event);

                continue;
            }

            $localNow = $now->setTimezone($subscription['timezone']);

            if ($localNow->toDateString() !== $event['local_date']
                || $subscription['last_logged_local_date'] === $event['local_date']) {
                $this->subscriptions->finishDelivery($eventKey, $event);

                continue;
            }

            try {
                $unsubscribeToken = $subscription['channel'] === 'email'
                    ? $this->subscriptions->unsubscribeToken((string) $subscription['id'])
                    : '';
                $this->delivery->sendReminder($subscription, $unsubscribeToken);
                $this->subscriptions->finishDelivery($eventKey, $event);
            } catch (Throwable $exception) {
                $attempts = (int) $event['attempts'];
                $retryDelays = [60, 300, 900, 3600, 21600];

                if ($attempts > count($retryDelays)) {
                    $this->subscriptions->finishDelivery($eventKey, $event);
                } else {
                    $this->subscriptions->retryDelivery($eventKey, $event, $now->timestamp + $retryDelays[$attempts - 1]);
                }

                Log::warning('SafeBite reminder delivery failed.', [
                    'subscription_id' => $subscription['id'],
                    'channel' => $subscription['channel'],
                    'attempt' => $attempts,
                    'exception' => $exception::class,
                ]);
            }
        }
    }
}
