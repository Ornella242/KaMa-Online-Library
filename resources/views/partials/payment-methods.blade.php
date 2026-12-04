{{--
    Sélecteur de paiement en ligne : carte bancaire (Stripe, EUR) ou Mobile Money (lomi., FCFA).

    Paramètres :
      $amountEur         float   Montant en EUR
      $payUrl            string  URL POST qui renvoie { checkout_url }
      $stripeConfigured  bool
      $lomiConfigured    bool
      $lomiQuote         array|null  ['amount', 'currency', 'label'] (LomiService::quote)
--}}
@php
    $lomiReady = (bool) ($lomiConfigured && $lomiQuote);
    $stripeReady = (bool) $stripeConfigured;
    $amountEurLabel = number_format((float) $amountEur, 2, ',', ' ').' €';
    $lomiLabel = $lomiQuote['label'] ?? '';
    $lomiCurrency = $lomiQuote['currency'] ?? '';
@endphp

@unless($stripeReady || $lomiReady)
    <div class="kkiapay-config-warning">
        <i class="bi bi-exclamation-triangle"></i>
        <div>
            <strong>Aucun moyen de paiement configuré</strong>
            <p>Renseignez <code>STRIPE_SECRET</code> et/ou <code>LOMI_SECRET_KEY</code> dans le fichier <code>.env</code>.</p>
        </div>
    </div>
@endunless

<div class="kkiapay-methods" role="radiogroup" aria-label="Moyen de paiement">
    <label class="{{ $stripeReady ? '' : 'is-disabled' }}">
        <input type="radio"
               name="payment_method"
               value="card"
               @checked($stripeReady)
               @disabled(! $stripeReady)>
        <span class="kkiapay-method-icon card"><i class="bi bi-credit-card-2-front"></i></span>
        <div>
            <strong>Carte bancaire (EUR)</strong>
            <small>{{ $stripeReady ? 'Visa, Mastercard via Stripe' : 'Stripe non configuré' }}</small>
        </div>
        <div class="kkiapay-card-logos">
            <img src="{{ asset('assets/images/element/visa.svg') }}" alt="Visa">
            <img src="{{ asset('assets/images/element/mastercard.svg') }}" alt="Mastercard">
        </div>
        <i class="bi bi-check-circle-fill"></i>
    </label>

    <label class="{{ $lomiReady ? '' : 'is-disabled' }}">
        <input type="radio"
               name="payment_method"
               value="lomi"
               @checked($lomiReady && ! $stripeReady)
               @disabled(! $lomiReady)>
        <span class="kkiapay-method-icon momo"><i class="bi bi-phone"></i></span>
        <div>
            <strong>Mobile Money @if($lomiReady)({{ $lomiLabel }})@endif</strong>
            <small>
                @if($lomiReady)
                    Wave, MTN Mobile Money et autres opérateurs (zone FCFA) via lomi.
                @else
                    lomi. non configuré
                @endif
            </small>
        </div>
        <i class="bi bi-check-circle-fill"></i>
    </label>
</div>

<div class="kkiapay-payment-summary">
    <div><span>Montant</span><strong data-pay-amount>{{ $amountEurLabel }}</strong></div>
    <div><span>Devise</span><strong data-pay-currency>EUR</strong></div>
    <div class="total"><span>Total maintenant</span><strong data-pay-amount>{{ $amountEurLabel }}</strong></div>
</div>

<div id="paymentFeedback" class="kkiapay-payment-feedback d-none" role="alert"></div>

<button type="button"
        id="openPayment"
        class="kkiapay-pay-button"
        @disabled(! $stripeReady && ! $lomiReady)>
    <span><i class="bi bi-lock-fill"></i> Payer maintenant</span>
    <strong data-pay-amount>{{ $amountEurLabel }}</strong>
</button>

<footer>
    <i class="bi bi-shield-lock"></i>
    <span id="payFooterText">Paiement sécurisé : carte (Stripe) ou Mobile Money (lomi.).</span>
</footer>

@push('styles')
<style>
.kkiapay-methods label.is-disabled { opacity: .55; pointer-events: none; }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const payButton = document.getElementById('openPayment');
    const feedback = document.getElementById('paymentFeedback');
    if (!payButton) return;

    const amountEurLabel = @json($amountEurLabel);
    const lomiLabel = @json($lomiLabel);
    const lomiCurrency = @json($lomiCurrency);
    const stripeOk = @json($stripeReady);
    const lomiOk = @json($lomiReady);

    const showFeedback = (message) => {
        feedback.className = 'kkiapay-payment-feedback error';
        feedback.textContent = message;
    };

    const selectedMethod = () => {
        const checked = document.querySelector('input[name="payment_method"]:checked');
        return checked ? checked.value : (stripeOk ? 'card' : 'lomi');
    };

    const refreshUi = () => {
        const isLomi = selectedMethod() === 'lomi';

        document.querySelectorAll('[data-pay-amount]').forEach((el) => {
            el.textContent = isLomi ? lomiLabel : amountEurLabel;
        });
        document.querySelectorAll('[data-pay-currency]').forEach((el) => {
            el.textContent = isLomi ? lomiCurrency : 'EUR';
        });
        document.getElementById('payFooterText').textContent = isLomi
            ? 'Paiement Mobile Money sécurisé via lomi. (montant en FCFA).'
            : 'Paiement carte sécurisé via Stripe (EUR).';

        payButton.disabled = !(isLomi ? lomiOk : stripeOk);
        payButton.querySelector('span').innerHTML = isLomi
            ? '<i class="bi bi-phone"></i> Payer en Mobile Money'
            : '<i class="bi bi-credit-card"></i> Payer par carte';
    };

    document.querySelectorAll('input[name="payment_method"]').forEach((input) => {
        input.addEventListener('change', refreshUi);
    });
    refreshUi();

    const setLoading = (loading) => {
        payButton.classList.toggle('loading', loading);
        if (loading) {
            payButton.disabled = true;
            payButton.querySelector('span').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Redirection…';
        } else {
            refreshUi();
        }
    };

    payButton.addEventListener('click', async () => {
        setLoading(true);
        feedback.classList.add('d-none');

        const body = new FormData();
        body.append('method', selectedMethod());

        try {
            const response = await fetch(@json($payUrl), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': @json(csrf_token()),
                },
                body,
            });
            const result = await response.json();

            if (!response.ok) {
                throw new Error(result.message || 'Impossible de préparer le paiement.');
            }
            if (!result.checkout_url) {
                throw new Error('URL de paiement manquante.');
            }

            window.location.assign(result.checkout_url);
        } catch (error) {
            showFeedback(error.message);
            setLoading(false);
        }
    });
});
</script>
@endpush
