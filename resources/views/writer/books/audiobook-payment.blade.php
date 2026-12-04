@extends('layouts.app')

@section('content')
<main class="kkiapay-checkout">
    <div class="container">
        <div class="kkiapay-checkout-heading">
            <div>
                <a href="{{ route('writer.books.audiobook', $book) }}">
                    <i class="bi bi-arrow-left"></i> Retour à la configuration
                </a>
                <span>Commande Audiobook #{{ $audiobookRequest->id }}</span>
                <h1>Régler ma commande d'audiobook</h1>
                <p>
                    {{ $book->title }} · Auteur : {{ auth()->user()->firstname }} {{ auth()->user()->lastname }}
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
                    <small>Détails de l'ouvrage</small>
                    <h2>{{ $book->title }}</h2>

                    <div class="mb-3 d-flex align-items-center gap-3">
                        @if($book->cover_image)
                            <img src="{{ asset('storage/' . $book->cover_image) }}" 
                                 alt="{{ $book->title }}" 
                                 style="width: 54px; height: 75px; object-fit: cover; border-radius: 6px; box-shadow: 0 4px 10px rgba(0,0,0,0.1);">
                        @endif
                        <div>
                            <div class="fw-bold">{{ $book->title }}</div>
                            <small class="text-muted"><i class="bi bi-mic me-1"></i>Voix : <strong>{{ $voiceName }}</strong></small>
                        </div>
                    </div>

                    <div>
                        <span>Volume du texte</span>
                        <strong>{{ number_format($audiobookRequest->characters, 0, ',', ' ') }} caractères</strong>
                    </div>

                    <div>
                        <span>Estimation ElevenLabs</span>
                        <strong>{{ number_format((float) $audiobookRequest->elevenlabs_cost, 2, ',', ' ') }} €</strong>
                    </div>

                    <div>
                        <span>Frais de service KaMa</span>
                        <strong>{{ number_format((float) $audiobookRequest->kama_fee, 2, ',', ' ') }} €</strong>
                    </div>

                    <div class="total">
                        <span>Total à payer</span>
                        <strong>{{ number_format((float) $audiobookRequest->total_amount, 2, ',', ' ') }} €</strong>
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
                        <h2>Choisissez votre moyen de paiement</h2>
                    </div>
                </header>

                @include('partials.payment-methods', [
                    'amountEur' => (float) $audiobookRequest->total_amount,
                    'payUrl' => route('writer.books.audiobook.pay', $book),
                ])
            </section>
        </div>
    </div>
</main>
@endsection
