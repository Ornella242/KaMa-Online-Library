<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Models\AudiobookRequest;
use App\Models\Book;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewAudiobookRequestNotification;
use App\Services\Audiobook\AudiobookAnalyzer;
use App\Services\Audiobook\ElevenLabsService;
use App\Services\PaymentFulfillmentService;
use App\Services\LomiService;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Throwable;

class AudiobookController extends Controller
{
    public function __construct(
        private AudiobookAnalyzer $analyzer,
        private ElevenLabsService $elevenLabsService
    ) {
    }

    public function index(Book $book)
    {
        abort_unless($book->user_id === auth()->id(), 403);

        abort_unless(
            $book->status === Book::STATUS_PUBLISHED,
            404
        );

        $analysis = $this->analyzer->analyze(
            $book->file_path
        );

        $statistics = $analysis['statistics'] ?? [];

        $estimatedCost = $statistics['elevenlabs_cost'] ?? 0;

        $kamaFee = round(
            ((float) $book->price) * 0.20,
            2
        );

        $totalAmount = round(
            $estimatedCost + $kamaFee,
            2
        );

        $audiobookRequest = $book->audiobookRequests()
            ->where('author_id', auth()->id())
            ->latest()
            ->first();

        $voicesResponse = $this->elevenLabsService->getVoices();

        $voices = $voicesResponse['voices'] ?? [];

        return view('writer.books.audiobook', compact(
            'book',
            'statistics',
            'voices',
            'audiobookRequest',
            'estimatedCost',
            'kamaFee',
            'totalAmount'
        ));
    }

    public function store(Request $request, Book $book)
    {
        abort_unless(
            $book->user_id === auth()->id(),
            403
        );

        abort_unless(
            $book->status === Book::STATUS_PUBLISHED,
            404
        );

        $validated = $request->validate([
            'voice_id' => [
                'required',
                'string',
                'max:255',
            ],
        ], [
            'voice_id.required' => 'Veuillez sélectionner une voix.',
        ]);

        $voicesResponse = $this->elevenLabsService->getVoices();
        $voices = $voicesResponse['voices'] ?? [];

        $selectedVoice = collect($voices)->firstWhere(
            'voice_id',
            $validated['voice_id']
        );

        if (!$selectedVoice) {
            return back()
                ->withErrors([
                    'voice_id' => 'La voix sélectionnée n’est pas disponible.',
                ])
                ->withInput();
        }

        $analysis = $this->analyzer->analyze(
            $book->file_path
        );

        $statistics = $analysis['statistics'] ?? [];

        $characters = (int) ($statistics['characters'] ?? 0);
        $words = (int) ($statistics['words'] ?? 0);
        $elevenLabsCost = (float) ($statistics['elevenlabs_cost'] ?? 0);

        $kamaFee = round(
            ((float) $book->price) * 0.20,
            2
        );

        $totalAmount = round(
            $elevenLabsCost + $kamaFee,
            2
        );

        $existingRequest = $book->audiobookRequests()
            ->where('author_id', auth()->id())
            ->whereIn('status', [
                AudiobookRequest::STATUS_PENDING_PAYMENT,
                AudiobookRequest::STATUS_PAID,
                AudiobookRequest::STATUS_QUEUED,
                AudiobookRequest::STATUS_GENERATING,
                AudiobookRequest::STATUS_ASSEMBLING,
            ])
            ->latest()
            ->first();

        if ($existingRequest) {
            if ($existingRequest->status === AudiobookRequest::STATUS_PENDING_PAYMENT) {
                $existingRequest->update([
                    'voice_id' => $selectedVoice['voice_id'],
                    'characters' => $characters,
                    'words' => $words,
                    'elevenlabs_cost' => $elevenLabsCost,
                    'kama_fee' => $kamaFee,
                    'total_amount' => $totalAmount,
                ]);

                return redirect()
                    ->route('writer.books.audiobook.payment', $book)
                    ->with('success', 'Votre demande d’audiobook a été mise à jour. Procédez maintenant au paiement pour la valider.');
            }

            return redirect()
                ->route('writer.books.audiobook', $book)
                ->with('info', 'Une demande d’audiobook est déjà en cours de traitement pour ce livre.');
        }

        $book->audiobookRequests()->create([
            'author_id' => auth()->id(),
            'voice_id' => $selectedVoice['voice_id'],
            'characters' => $characters,
            'words' => $words,
            'elevenlabs_cost' => $elevenLabsCost,
            'kama_fee' => $kamaFee,
            'total_amount' => $totalAmount,
            'status' => AudiobookRequest::STATUS_PENDING_PAYMENT,
        ]);

        return redirect()
            ->route('writer.books.audiobook.payment', $book)
            ->with('success', 'Votre demande d’audiobook a été enregistrée. Procédez maintenant au paiement pour finaliser votre commande.');
    }

    /**
     * Page de paiement de l'audiobook.
     */
    public function payment(Book $book, StripeService $stripe, LomiService $lomi)
    {
        abort_unless($book->user_id === auth()->id(), 403);
        abort_unless($book->status === Book::STATUS_PUBLISHED, 404);

        $audiobookRequest = $book->audiobookRequests()
            ->where('author_id', auth()->id())
            ->where('status', AudiobookRequest::STATUS_PENDING_PAYMENT)
            ->latest()
            ->firstOrFail();

        $voicesResponse = $this->elevenLabsService->getVoices();
        $voices = $voicesResponse['voices'] ?? [];
        $selectedVoice = collect($voices)->firstWhere('voice_id', $audiobookRequest->voice_id);
        $voiceName = $selectedVoice['name'] ?? $audiobookRequest->voice_id;

        return view('writer.books.audiobook-payment', [
            'book' => $book,
            'audiobookRequest' => $audiobookRequest,
            'voiceName' => $voiceName,
            'stripeConfigured' => $stripe->isConfigured(),
            'stripeTestMode' => $stripe->isTestMode(),
            'lomiConfigured' => $lomi->isConfigured(),
            'lomiSandbox' => $lomi->isSandbox(),
            'lomiQuote' => $lomi->quoteForDisplay((float) $audiobookRequest->total_amount),
        ]);
    }

    /**
     * Préparation du paiement en ligne (Stripe ou lomi.).
     */
    public function pay(Request $request, Book $book, StripeService $stripe, LomiService $lomi)
    {
        abort_unless($book->user_id === auth()->id(), 403);
        abort_unless($book->status === Book::STATUS_PUBLISHED, 404);

        $audiobookRequest = $book->audiobookRequests()
            ->where('author_id', auth()->id())
            ->where('status', AudiobookRequest::STATUS_PENDING_PAYMENT)
            ->latest()
            ->firstOrFail();

        if ($request->input('method', 'card') === 'lomi') {
            abort_unless($lomi->isConfigured(), 503, 'lomi. n’est pas encore configuré.');

            try {
                $session = $lomi->startCheckout(
                    'audiobook',
                    $audiobookRequest->id,
                    (float) $audiobookRequest->total_amount,
                    [
                        'audiobook_request_id' => (string) $audiobookRequest->id,
                        'book_id' => (string) $book->id,
                        'user_id' => (string) auth()->id(),
                    ],
                    [
                        'name' => trim(auth()->user()->firstname.' '.auth()->user()->lastname),
                        'email' => auth()->user()->email,
                    ],
                    'Commande Audiobook KaMa — '.$book->title,
                    route('writer.books.audiobook', $book),
                    route('writer.books.audiobook.payment', $book)
                );
            } catch (Throwable $exception) {
                report($exception);

                return response()->json([
                    'message' => $exception->getMessage(),
                ], 502);
            }

            return response()->json([
                'checkout_url' => $session['url'],
                'checkout_id' => $session['checkout']->session_id,
                'payment' => [
                    'reference' => 'AUDIO-'.$audiobookRequest->id,
                    'amount' => $session['quote']['amount'],
                    'currency' => $session['quote']['currency'],
                    'amount_eur' => (float) $audiobookRequest->total_amount,
                    'label' => $session['quote']['label'],
                ],
            ]);
        }

        // Par défaut: Stripe (Carte bancaire)
        abort_unless($stripe->isConfigured(), 503, 'Stripe n’est pas encore configuré.');

        try {
            $checkout = $stripe->createCheckout(
                (float) $audiobookRequest->total_amount,
                [
                    'name' => trim(auth()->user()->firstname . ' ' . auth()->user()->lastname),
                    'email' => auth()->user()->email,
                    'custom' => [
                        'type' => 'audiobook',
                        'audiobook_request_id' => (string) $audiobookRequest->id,
                        'book_id' => (string) $book->id,
                        'user_id' => (string) auth()->id(),
                    ],
                ],
                route('writer.books.audiobook.success', $book) . '?session_id={CHECKOUT_SESSION_ID}',
                route('writer.books.audiobook.payment', $book),
                'Commande Audiobook KaMa — ' . $book->title
            );
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 502);
        }

        return response()->json([
            'checkout_url' => $checkout['url'],
            'checkout_id' => $checkout['id'],
            'payment' => [
                'reference' => 'AUDIO-' . $audiobookRequest->id,
                'amount' => (float) $audiobookRequest->total_amount,
                'currency' => 'EUR',
            ],
        ]);
    }

    /**
     * Confirmation de paiement suite au retour Stripe.
     * (Le retour lomi. passe par LomiReturnController.)
     */
    public function success(
        Request $request,
        Book $book,
        StripeService $stripe,
        PaymentFulfillmentService $fulfillment
    ) {
        abort_unless($book->user_id === auth()->id(), 403);

        $sessionId = $request->query('session_id');

        if ($sessionId && $stripe->isConfigured()) {
            $session = $stripe->retrieveCheckout($sessionId);
            $paymentStatus = strtolower((string) ($session['payment_status'] ?? ''));

            if ($paymentStatus === 'paid') {
                $custom = (array) ($session['metadata'] ?? []);
                $transactionId = (string) (
                    ($session['payment_intent'] ?? null)
                    ?: ($session['id'] ?? null)
                    ?: ('stripe-' . uniqid())
                );

                $fulfillment->handlePaidCheckout($custom, $transactionId, 'stripe');
            }
        }

        return redirect()
            ->route('writer.books.audiobook', $book)
            ->with('success', 'Paiement confirmé avec succès ! Votre commande d’audiobook a été transmise à KaMa.');
    }
}