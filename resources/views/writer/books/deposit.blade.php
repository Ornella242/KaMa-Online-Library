@extends('layouts.app')

@section('content')
<main class="kkiapay-checkout">
    <div class="container">
        <div class="kkiapay-checkout-heading">
            <div>
                <a href="{{ route('writer.books') }}">
                    <i class="bi bi-arrow-left"></i> Ma bibliothèque
                </a>
                <span>Publication KaMa</span>
                <h1>Finaliser les frais de publication</h1>
                <p>Payez les frais de dépôt par carte (Stripe) ou Mobile Money (lomi.) pour soumettre votre livre à la vérification.</p>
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
                    <span>
                        <i class="bi {{ $book->type === 'audio' ? 'bi-headphones' : 'bi-file-earmark-text' }}"></i>
                        {{ $book->type === 'audio' ? 'Livre audio' : 'Ebook' }}
                    </span>
                </div>

                <div class="kkiapay-order-content">
                    <small>Ouvrage concerné</small>
                    <h2>{{ $book->title }}</h2>
                    <div><span>Statut actuel</span><strong>Brouillon</strong></div>
                    <div><span>Frais d’enregistrement</span><strong>{{ number_format($fee->amount, 2, '.', ',') }} €</strong></div>
                    <div class="total"><span>Total à payer</span><strong>{{ number_format($fee->amount, 2, '.', ',') }} €</strong></div>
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
                    'amountEur' => (float) $fee->amount,
                    'payUrl' => route('books.payment.publication', $book),
                ])
            </section>
        </div>
    </div>
</main>
@endsection
