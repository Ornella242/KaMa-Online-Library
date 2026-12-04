<?php

namespace App\Http\Controllers;

use App\Models\LomiCheckout;
use App\Services\LomiService;

/**
 * Retour du client après la page de paiement lomi. (success_url).
 * Vérifie le paiement côté serveur puis redirige vers la page KaMa concernée.
 */
class LomiReturnController extends Controller
{
    public function __invoke(LomiCheckout $lomiCheckout, LomiService $lomi)
    {
        $result = $lomi->confirm($lomiCheckout);
        $lomiCheckout->refresh();

        if ($result['ok']) {
            return redirect()
                ->to($result['redirect'] ?? $lomiCheckout->success_redirect ?? url('/'))
                ->with('success', $result['message'] ?? 'Paiement confirmé.');
        }

        if (in_array($lomiCheckout->status, [LomiCheckout::STATUS_EXPIRED, LomiCheckout::STATUS_FAILED], true)) {
            return redirect()
                ->to($lomiCheckout->cancel_redirect ?? url('/'))
                ->with('error', 'Le paiement lomi. n’a pas abouti. Vous pouvez réessayer.');
        }

        return redirect()
            ->to($lomiCheckout->success_redirect ?? url('/'))
            ->with('success', 'Paiement reçu, confirmation en cours. Cela peut prendre quelques instants.');
    }
}
