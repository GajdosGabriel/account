<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Rules\PublicWebhookUrl;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = DB::transaction(function () {
            $locked = WebhookDelivery::with('endpoint')->lockForUpdate()->find($this->deliveryId);

            if (! $locked || $locked->isDelivered() || $locked->failed_at !== null || ! $locked->endpoint?->is_active) {
                return null;
            }

            if ($locked->attempts > 0 && ($locked->next_attempt_at === null || $locked->next_attempt_at->isFuture())) {
                return null;
            }

            $locked->forceFill([
                'attempts' => $locked->attempts + 1,
                'next_attempt_at' => now()->addMinutes(5),
            ])->save();

            return $locked;
        });

        if (! $delivery) {
            return;
        }

        $endpoint = $delivery->endpoint;

        // Kontrola aj pri odoslaní: staršie endpointy vznikli pred pravidlom
        // a DNS verejnej domény sa dá neskôr presmerovať do vnútornej siete.
        if (! PublicWebhookUrl::allowed($endpoint->url)) {
            $delivery->forceFill([
                'response_status' => null,
                'response_body' => 'Adresa nie je verejná https adresa, doručenie zablokované.',
                'failed_at' => now(),
                'next_attempt_at' => null,
            ])->save();

            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();

        try {
            // Bez presmerovaní – 302 by inak obišlo kontrolu adresy vyššie.
            $response = Http::timeout(config('accounts.webhooks.timeout'))
                ->withoutRedirecting()
                ->withHeaders([
                    config('accounts.webhooks.signature_header') => WebhookDispatcher::signature($endpoint->secret, $timestamp, $body),
                    config('accounts.webhooks.timestamp_header') => (string) $timestamp,
                    'Content-Type' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);

            $delivery->forceFill([
                'response_status' => $response->status(),
                'response_body' => mb_substr($response->body(), 0, 2000),
            ]);

            if ($response->successful()) {
                $delivery->forceFill(['delivered_at' => now(), 'next_attempt_at' => null])->save();

                return;
            }
        } catch (\Throwable $e) {
            $delivery->forceFill(['response_status' => null, 'response_body' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        $this->scheduleRetry($delivery);
    }

    protected function scheduleRetry(WebhookDelivery $delivery): void
    {
        $max = (int) config('accounts.webhooks.max_attempts');

        if ($delivery->attempts >= $max) {
            $delivery->forceFill(['failed_at' => now(), 'next_attempt_at' => null])->save();

            return;
        }

        $backoff = config('accounts.webhooks.backoff');
        $delay = $backoff[min($delivery->attempts - 1, count($backoff) - 1)] ?? 3600;

        $delivery->forceFill(['next_attempt_at' => now()->addSeconds($delay)])->save();
    }
}
