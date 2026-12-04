@extends('layouts.app')

@section('content')
<main class="kkiapay-checkout">
    <div class="container">
        <div class="kkiapay-checkout-heading">
            <div>
                <a href="{{ route('writer.books') }}">
                    <i class="bi bi-arrow-left"></i> Mes livres
                </a>
                <span>Sponsoring</span>
                <h1>Payer le sponsoring</h1>
                <p>{{ $sponsorship->book->title }} · {{ $sponsorship->plan->name ?? 'Formule' }}</p>
            </div>
            @if(($stripeConfigured && $stripeTestMode) || ($lomiConfigured && $lomiSandbox))
                <span class="kkiapay-sandbox-badge"><i class="bi bi-shield-check"></i> Mode test</span>
            @endif
        </div>

        <div class="kkiapay-checkout-layout">
            <aside class="kkiapay-order-card">
                <div class="kkiapay-order-content">
                    <small>Formule</small>
                    <h2>{{ $sponsorship->plan->name ?? 'Sponsoring' }}</h2>
                    <div><span>Durée</span><strong>{{ $sponsorship->plan->duration_days ?? '—' }} jours</strong></div>
                    <div class="total"><span>Total</span><strong>{{ number_format($sponsorship->amount, 2, '.', ',') }} €</strong></div>
                </div>
            </aside>

            <section class="kkiapay-payment-card">
                <header>
                    <span><i class="bi bi-wallet2"></i></span>
                    <div>
                        <small>Paiement sécurisé</small>
                        <h2>Choisissez votre moyen</h2>
                    </div>
                </header>

                @include('partials.payment-methods', [
                    'amountEur' => (float) $sponsorship->amount,
                    'payUrl' => route('writer.sponsorship.pay', $sponsorship),
                ])
            </section>
        </div>
    </div>
</main>
@endsection
