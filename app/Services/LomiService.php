<?php

namespace App\Services;

use App\Models\LomiCheckout;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Paiements en ligne via lomi. (Mobile Money / Wave / cartes, zone FCFA).
 *
 * Flux : création d'une session de paiement hébergée → redirection du client
 * vers checkout_url → retour sur /paiement/lomi/retour/{reference} et/ou
 * webhook → vérification côté serveur (GET /checkout-sessions/{id}) → livraison.
 *
 * Docs : https://docs.lomi.africa
 */
class LomiService
{
    /** Parité fixe 1 EUR = 655,957 FCFA (XOF et XAF). */
    public const EUR_TO_CFA = 655.957;

    private const LIVE_URL = 'https://api.lomi.africa';

    private const SANDBOX_URL = 'https://sandbox.api.lomi.africa';

    /** Statuts lomi. considérés comme « payé ». */
    private const PAID_STATUSES = ['completed', 'paid', 'succeeded', 'success'];

    /** Statuts lomi. considérés comme définitivement non payés. */
    private const CLOSED_STATUSES = ['expired', 'failed', 'cancelled', 'canceled'];

    public function __construct(private PaymentFulfillmentService $fulfillment)
    {
    }

    public function isConfigured(): bool
    {
        return filled(config('services.lomi.secret_key'));
    }

    public function isSandbox(): bool
    {
        $override = (string) config('services.lomi.base_url', '');
        if ($override !== '') {
            return str_contains($override, 'sandbox');
        }

        return ! str_starts_with((string) config('services.lomi.secret_key', ''), 'lomi_sk_live_');
    }

    public function baseUrl(): string
    {
        $override = rtrim((string) config('services.lomi.base_url', ''), '/');
        if ($override !== '') {
            return $override;
        }

        return $this->isSandbox() ? self::SANDBOX_URL : self::LIVE_URL;
    }

    public function currency(): string
    {
        return strtoupper((string) config('services.lomi.currency', 'XOF')) ?: 'XOF';
    }

    /**
     * Taux 1 EUR → devise facturée par lomi.
     */
    public function rateFromEur(): float
    {
        return match ($this->currency()) {
            'XOF', 'XAF' => self::EUR_TO_CFA,
            'EUR' => 1.0,
            default => throw new RuntimeException(
                'Devise lomi. non prise en charge par KaMa : '.$this->currency().'. Utilisez XOF, XAF ou EUR.'
            ),
        };
    }

    /**
     * Convertit un montant KaMa (EUR) dans la devise facturée par lomi.
     *
     * @return array{amount: float, currency: string, label: string}
     */
    public function quote(float|string $amountEur): array
    {
        $currency = $this->currency();
        $converted = ((float) $amountEur) * $this->rateFromEur();

        if (in_array($currency, ['XOF', 'XAF'], true)) {
            // Le FCFA s'utilise sans décimales.
            $amount = (float) max(1, (int) round($converted));
            $label = number_format($amount, 0, ',', ' ').' FCFA';
        } else {
            $amount = round($converted, 2);
            $label = number_format($amount, 2, ',', ' ').' €';
        }

        return [
            'amount' => $amount,
            'currency' => $currency,
            'label' => $label,
        ];
    }

    /**
     * Montant à afficher sur les pages de paiement, ou null si lomi. est indisponible.
     *
     * @return array{amount: float, currency: string, label: string}|null
     */
    public function quoteForDisplay(float|string $amountEur): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            return $this->quote($amountEur);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Crée une session de paiement lomi. et l'enregistre localement.
     *
     * @param  array<string, scalar|null>  $metadata  Métadonnées pour PaymentFulfillmentService (type, ids…)
     * @param  array{name?:string|null,email?:string|null,phone?:string|null,country?:string|null,city?:string|null}  $customer
     * @return array{checkout: LomiCheckout, url: string, quote: array{amount: float, currency: string, label: string}}
     */
    public function startCheckout(
        string $type,
        string|int $payableId,
        float|string $amountEur,
        array $metadata,
        array $customer,
        string $title,
        string $successRedirect,
        string $cancelRedirect
    ): array {
        abort_unless($this->isConfigured(), 503, 'lomi. n’est pas encore configuré.');
        abort_if((float) $amountEur <= 0, 422, 'Montant de paiement invalide.');

        $quote = $this->quote($amountEur);

        $cleanMetadata = ['type' => $type];
        foreach ($metadata as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $cleanMetadata[(string) $key] = (string) $value;
        }

        $checkout = LomiCheckout::query()->create([
            'reference' => (string) Str::uuid(),
            'type' => $type,
            'payable_id' => (string) $payableId,
            'metadata' => $cleanMetadata,
            'amount_eur' => round((float) $amountEur, 2),
            'amount' => $quote['amount'],
            'currency' => $quote['currency'],
            'status' => LomiCheckout::STATUS_PENDING,
            'success_redirect' => $successRedirect,
            'cancel_redirect' => $cancelRedirect,
        ]);

        $payload = array_filter([
            'amount' => $quote['amount'],
            'currency_code' => $quote['currency'],
            'title' => Str::limit($title, 120, ''),
            'description' => 'KaMa Online Library',
            'customer_name' => $customer['name'] ?? null,
            'customer_email' => $customer['email'] ?? null,
            'customer_phone' => $customer['phone'] ?? null,
            'customer_country' => $customer['country'] ?? null,
            'customer_city' => $customer['city'] ?? null,
            'success_url' => route('lomi.return', $checkout),
            'cancel_url' => $cancelRedirect,
            'metadata' => $cleanMetadata + ['kama_ref' => $checkout->reference],
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $response = $this->client()->post('/checkout-sessions', $payload);
        } catch (Throwable $exception) {
            report($exception);
            $checkout->update(['status' => LomiCheckout::STATUS_FAILED]);

            throw new RuntimeException('Impossible de joindre lomi. Réessayez dans un instant.');
        }

        $body = (array) ($response->json() ?? []);
        $sessionId = (string) ($body['checkout_session_id'] ?? $body['id'] ?? '');
        $url = (string) ($body['checkout_url'] ?? $body['url'] ?? '');

        if ($response->failed() || $sessionId === '' || $url === '') {
            Log::warning('lomi. checkout session refusée', [
                'http_status' => $response->status(),
                'body' => $body,
                'reference' => $checkout->reference,
            ]);
            $checkout->update(['status' => LomiCheckout::STATUS_FAILED]);

            throw new RuntimeException($this->errorMessage($body, 'Impossible de créer le paiement lomi.'));
        }

        $checkout->update(['session_id' => $sessionId]);

        return [
            'checkout' => $checkout->fresh(),
            'url' => $url,
            'quote' => $quote,
        ];
    }

    public function fetchSession(string $sessionId): ?array
    {
        return $this->getJson('/checkout-sessions/'.rawurlencode($sessionId));
    }

    public function fetchTransaction(string $transactionId): ?array
    {
        return $this->getJson('/transactions/'.rawurlencode($transactionId));
    }

    /**
     * Vérifie la session auprès de lomi. et livre la commande si elle est payée.
     *
     * @return array{status: string, ok: bool, redirect?: string|null, message?: string|null}
     */
    public function confirm(LomiCheckout $checkout, ?string $transactionId = null): array
    {
        if ($checkout->status === LomiCheckout::STATUS_COMPLETED) {
            return ['status' => LomiCheckout::STATUS_COMPLETED, 'ok' => true];
        }

        if (! $this->isConfigured() || blank($checkout->session_id)) {
            return ['status' => $checkout->status, 'ok' => false];
        }

        $session = $this->fetchSession((string) $checkout->session_id);
        if (! $session) {
            return ['status' => $checkout->status, 'ok' => false];
        }

        $remoteStatus = strtolower((string) ($session['status'] ?? ''));

        if (in_array($remoteStatus, self::CLOSED_STATUSES, true)) {
            if ($checkout->isPending()) {
                $checkout->update([
                    'status' => $remoteStatus === 'expired'
                        ? LomiCheckout::STATUS_EXPIRED
                        : LomiCheckout::STATUS_FAILED,
                ]);
            }

            return ['status' => $checkout->status, 'ok' => false];
        }

        if (! in_array($remoteStatus, self::PAID_STATUSES, true)) {
            return ['status' => LomiCheckout::STATUS_PENDING, 'ok' => false];
        }

        if (! $this->amountMatches($checkout, $session)) {
            Log::error('lomi. montant payé différent du montant attendu', [
                'reference' => $checkout->reference,
                'expected' => [(float) $checkout->amount, $checkout->currency],
                'received' => [$session['amount'] ?? null, $session['currency_code'] ?? null],
            ]);

            return ['status' => LomiCheckout::STATUS_PENDING, 'ok' => false];
        }

        return $this->fulfill(
            $checkout,
            $transactionId ?: (string) ($session['transaction_id'] ?? $checkout->session_id)
        );
    }

    /**
     * Vérifie la dernière session lomi. en attente pour un objet payé.
     *
     * @return array{status: string, ok: bool, redirect?: string|null, message?: string|null}|null
     */
    public function confirmLatestFor(string $type, string|int $payableId): ?array
    {
        $checkout = LomiCheckout::query()
            ->where('type', $type)
            ->where('payable_id', (string) $payableId)
            ->whereIn('status', [LomiCheckout::STATUS_PENDING, LomiCheckout::STATUS_COMPLETED])
            ->latest('id')
            ->first();

        return $checkout ? $this->confirm($checkout) : null;
    }

    /**
     * Livraison idempotente (verrou sur la ligne lomi_checkouts).
     *
     * @return array{status: string, ok: bool, redirect?: string|null, message?: string|null}
     */
    private function fulfill(LomiCheckout $checkout, string $transactionId): array
    {
        return DB::transaction(function () use ($checkout, $transactionId) {
            $locked = LomiCheckout::query()->lockForUpdate()->findOrFail($checkout->id);

            if ($locked->status === LomiCheckout::STATUS_COMPLETED) {
                return ['status' => LomiCheckout::STATUS_COMPLETED, 'ok' => true];
            }

            try {
                $result = $this->fulfillment->handlePaidCheckout(
                    (array) $locked->metadata,
                    $transactionId,
                    'lomi'
                );
            } catch (Throwable $exception) {
                report($exception);
                Log::error('lomi. livraison échouée', [
                    'reference' => $locked->reference,
                    'message' => $exception->getMessage(),
                ]);

                return ['status' => LomiCheckout::STATUS_PENDING, 'ok' => false];
            }

            if (! ($result['ok'] ?? false)) {
                Log::error('lomi. livraison refusée', [
                    'reference' => $locked->reference,
                    'result' => $result,
                ]);

                return [
                    'status' => LomiCheckout::STATUS_PENDING,
                    'ok' => false,
                    'message' => $result['message'] ?? null,
                ];
            }

            $locked->update([
                'status' => LomiCheckout::STATUS_COMPLETED,
                'transaction_id' => $transactionId,
                'completed_at' => now(),
            ]);

            return [
                'status' => LomiCheckout::STATUS_COMPLETED,
                'ok' => true,
                'redirect' => $result['redirect'] ?? null,
                'message' => $result['message'] ?? null,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function amountMatches(LomiCheckout $checkout, array $session): bool
    {
        if (! isset($session['amount']) || ! is_numeric($session['amount'])) {
            return true;
        }

        $currency = strtoupper((string) ($session['currency_code'] ?? $checkout->currency));
        if ($currency !== strtoupper($checkout->currency)) {
            return false;
        }

        return abs((float) $session['amount'] - (float) $checkout->amount) < 0.01;
    }

    private function getJson(string $path): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $response = $this->client()->get($path);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if ($response->failed()) {
            Log::warning('lomi. GET échoué', [
                'path' => $path,
                'http_status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();

        return is_array($body) ? (array) ($body['data'] ?? $body) : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withHeaders(['X-API-KEY' => (string) config('services.lomi.secret_key')])
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function errorMessage(array $body, string $fallback): string
    {
        $message = data_get($body, 'message')
            ?? data_get($body, 'error.message')
            ?? data_get($body, 'error');

        if (is_array($message)) {
            $message = implode(' ', array_filter(array_map('strval', $message)));
        }

        return filled($message) ? (string) $message : $fallback;
    }
}
