@extends('layouts.app')

@section('content')
<main class="kkiapay-checkout">
    <div class="container">
        <div class="kkiapay-checkout-heading">
            <div>
                <a href="{{ route('cart.index') }}">
                    <i class="bi bi-arrow-left"></i> Panier
                </a>
                <span>Commande {{ $order->reference }}</span>
                <h1>Payer ma commande</h1>
                <p>
                    {{ $order->fullName() }} · {{ $order->email }}
                    @if($order->phone) · {{ $order->phone }} @endif
                    @if($order->country) · {{ $order->country->name }} @endif
                </p>
            </div>
            @if(($stripeConfigured && $stripeTestMode) || ($lomiConfigured && $lomiSandbox))
                <span class="kkiapay-sandbox-badge">
                    <i class="bi bi-shield-check"></i>
                    Mode test
                </span>
            @endif
        </div>

        <div class="kkiapay-checkout-layout">
            <aside class="kkiapay-order-card">
                <div class="kkiapay-order-content">
                    <small>Articles</small>
                    <h2>{{ $order->items->count() }} livre(s)</h2>
                    @foreach($order->items as $item)
                        <div>
                            <span>{{ $item->title }}</span>
                            <strong>{{ number_format($item->unit_price, 2, '.', ',') }}€</strong>
                        </div>
                    @endforeach
                    <div class="total">
                        <span>Total catalogue</span>
                        <strong>{{ number_format($order->amount, 2, '.', ',') }}€</strong>
                    </div>
                    @if($lomiQuote)
                        <div class="mt-2" style="font-size:.85rem;color:#777;">
                            En Mobile Money : <strong>{{ $lomiQuote['label'] }}</strong>
                        </div>
                    @endif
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
                    'amountEur' => (float) $order->amount,
                    'payUrl' => route('checkout.pay', $order),
                ])
            </section>
        </div>
    </div>
</main>
@endsection
