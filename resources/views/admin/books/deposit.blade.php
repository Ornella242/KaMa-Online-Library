@extends('layouts.admin')

@section('title', 'Frais de publication')
@section('page-title', 'Paiement publication')

@section('admin-content')
<main class="kkiapay-checkout">
    <div class="container-fluid px-0">
        <div class="kkiapay-checkout-heading">
            <div>
                <a href="{{ route('admin.books.index') }}">
                    <i class="bi bi-arrow-left"></i> Mes livres
                </a>
                <span>Publication KaMa</span>
                <h1>Finaliser les frais de publication</h1>
                <p>Payez les frais de dépôt par carte (Stripe) ou Mobile Money (lomi.).</p>
            </div>
            @if(($stripeConfigured && $stripeTestMode) || ($lomiConfigured && $lomiSandbox))
                <span class="kkiapay-sandbox-badge"><i class="bi bi-shield-check"></i> Mode test</span>
            @endif
        </div>

        <div class="kkiapay-checkout-layout">
            <aside class="kkiapay-order-card">
                <div class="kkiapay-order-cover">
                    <img src="{{ $book->cover_image
                        ? asset('storage/'.$book->cover_image)
                        : asset('assets/images/book/01.jpg') }}"
                         alt="Couverture de {{ $book->title }}">
                </div>
                <div class="kkiapay-order-content">
                    <small>Ouvrage</small>
                    <h2>{{ $book->title }}</h2>
                    <div class="total"><span>Total</span><strong>{{ number_format($fee->amount, 2, '.', ',') }} €</strong></div>
                </div>
            </aside>

            <section class="kkiapay-payment-card">
                @include('partials.payment-methods', [
                    'amountEur' => (float) $fee->amount,
                    'payUrl' => route('books.payment.publication', $book),
                ])
            </section>
        </div>
    </div>
</main>
@endsection
