<?php

namespace App\Http\Controllers;

use App\Models\LomiCheckout;
use App\Services\LomiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook lomi. (PAYMENT_SUCCEEDED, PAYMENT_FAILED…).
 *
 * Le contenu du webhook n'est jamais cru tel quel : il sert seulement à
 * retrouver la session concernée, dont le statut est ensuite relu auprès
 * de l'API lomi. (GET /checkout-sessions/{id}) avant toute livraison.
 */
class LomiWebhookController extends Controller
{
    public function __invoke(Request $request, LomiService $lomi)
    {
        $payload = (array) $request->all();

        $sessionId = $this->findValue($payload, ['checkout_session_id', 'checkoutSessionId']);
        $reference = $this->findValue($payload, ['kama_ref']);
        $transactionId = $this->findValue($payload, ['transaction_id', 'transactionId']);

        $checkout = $this->findCheckout($sessionId, $reference);

        // Le webhook ne porte qu'un identifiant de transaction : on relit la transaction.
        if (! $checkout && $transactionId) {
            $transaction = $lomi->fetchTransaction($transactionId);
            $checkout = $this->findCheckout(
                $this->findValue((array) $transaction, ['checkout_session_id', 'checkoutSessionId']),
                $this->findValue((array) $transaction, ['kama_ref'])
            );
        }

        if ($checkout) {
            $result = $lomi->confirm($checkout, $transactionId);

            return response()->json([
                'received' => true,
                'status' => $result['status'],
            ]);
        }

        // Dernier recours : revérifier les paiements lomi. récents encore en attente.
        $swept = 0;
        LomiCheckout::query()
            ->where('status', LomiCheckout::STATUS_PENDING)
            ->whereNotNull('session_id')
            ->where('created_at', '>=', now()->subHours(6))
            ->latest('id')
            ->limit(10)
            ->get()
            ->each(function (LomiCheckout $pending) use ($lomi, &$swept) {
                if ($lomi->confirm($pending)['ok']) {
                    $swept++;
                }
            });

        if ($swept === 0) {
            Log::info('lomi. webhook sans session KaMa correspondante', [
                'event' => $this->findValue($payload, ['event', 'event_type', 'type']),
                'transaction_id' => $transactionId,
            ]);
        }

        return response()->json(['received' => true, 'confirmed' => $swept]);
    }

    private function findCheckout(?string $sessionId, ?string $reference): ?LomiCheckout
    {
        if ($sessionId) {
            $checkout = LomiCheckout::query()->where('session_id', $sessionId)->first();
            if ($checkout) {
                return $checkout;
            }
        }

        if ($reference) {
            return LomiCheckout::query()->where('reference', $reference)->first();
        }

        return null;
    }

    /**
     * Cherche la première valeur scalaire d'une des clés, à n'importe quel niveau.
     *
     * @param  array<mixed>  $data
     * @param  list<string>  $keys
     */
    private function findValue(array $data, array $keys, int $depth = 0): ?string
    {
        if ($depth > 5) {
            return null;
        }

        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key]) && (string) $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        foreach ($data as $value) {
            if (is_array($value)) {
                $found = $this->findValue($value, $keys, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
