<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\Country;
use App\Models\Order;
use App\Models\Payment;
use App\Services\CartService;
use App\Services\LomiService;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

class CheckoutController extends Controller
{
    public function __construct(private CartService $cart)
    {
    }

    public function show()
    {
        $items = $this->cart->items();

        if ($items === []) {
            return redirect()
                ->route('cart.index')
                ->with('error', 'Votre panier est vide.');
        }

        $books = $this->cart->books();
        $total = $this->cart->total();
        $countries = Country::query()->orderBy('name')->get();
        $user = Auth::user();

        return view('checkout.show', compact('items', 'books', 'total', 'countries', 'user'));
    }

    public function store(Request $request)
    {
        $items = $this->cart->items();

        if ($items === []) {
            return redirect()
                ->route('cart.index')
                ->with('error', 'Votre panier est vide.');
        }

        $validated = $request->validate([
            'firstname' => ['required', 'string', 'max:100'],
            'lastname' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'country_id' => ['required', 'exists:countries,id'],
            'city' => ['required', 'string', 'max:100'],
        ]);

        $books = Book::query()
            ->published()
            ->whereIn('id', array_keys($items))
            ->get()
            ->keyBy('id');

        if ($books->isEmpty()) {
            $this->cart->clear();

            return redirect()
                ->route('cart.index')
                ->with('error', 'Les livres de votre panier ne sont plus disponibles.');
        }

        $orderItems = [];
        $amount = 0.0;

        foreach ($items as $bookId => $item) {
            $book = $books->get($bookId);
            if (! $book) {
                continue;
            }

            if (Auth::check() && Auth::id() === $book->user_id) {
                continue;
            }

            if (Auth::check() && $this->userOwnsBook(Auth::id(), $book->id)) {
                continue;
            }

            $price = (float) $book->price;
            $amount += $price;
            $orderItems[] = [
                'book_id' => $book->id,
                'title' => $book->title,
                'book_type' => $book->type,
                'unit_price' => $price,
            ];
        }

        if ($orderItems === [] || $amount <= 0) {
            return redirect()
                ->route('cart.index')
                ->with('error', 'Aucun livre achetable dans votre panier.');
        }

        $order = DB::transaction(function () use ($validated, $orderItems, $amount) {
            $order = Order::query()->create([
                'reference' => 'ORD-'.strtoupper(Str::random(10)),
                'user_id' => Auth::id(),
                'firstname' => $validated['firstname'],
                'lastname' => $validated['lastname'],
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'],
                'country_id' => $validated['country_id'],
                'city' => $validated['city'],
                'amount' => $amount,
                'currency' => 'EUR',
                'status' => Order::STATUS_PENDING,
                'payment_method' => 'stripe',
            ]);

            foreach ($orderItems as $line) {
                $order->items()->create($line);
            }

            return $order;
        });

        $this->cart->clear();

        return redirect()->route('checkout.payment', $order);
    }

    public function payment(Order $order, StripeService $stripe, LomiService $lomi)
    {
        abort_unless($order->status === Order::STATUS_PENDING, 409, 'Cette commande n’est plus en attente de paiement.');

        $order->load(['items.book', 'country']);

        return view('checkout.payment', [
            'order' => $order,
            'stripeConfigured' => $stripe->isConfigured(),
            'stripeTestMode' => $stripe->isTestMode(),
            'lomiConfigured' => $lomi->isConfigured(),
            'lomiSandbox' => $lomi->isSandbox(),
            'lomiQuote' => $lomi->quoteForDisplay((float) $order->amount),
        ]);
    }

    public function preparePayment(Request $request, Order $order, StripeService $stripe, LomiService $lomi)
    {
        abort_unless($order->status === Order::STATUS_PENDING, 409, 'Cette commande n’est plus en attente de paiement.');

        if ($request->input('method', 'card') === 'lomi') {
            return $this->prepareLomi($order, $lomi);
        }

        return $this->prepareStripe($order, $stripe);
    }

    private function prepareStripe(Order $order, StripeService $stripe)
    {
        abort_unless($stripe->isConfigured(), 503, 'Stripe n’est pas encore configuré.');
        abort_unless(
            strtoupper((string) $order->currency) === 'EUR',
            409,
            'Le paiement Stripe est configuré en EUR.'
        );

        try {
            $checkout = $stripe->createCheckout(
                (float) $order->amount,
                [
                    'name' => $order->fullName(),
                    'email' => $order->email,
                    'custom' => [
                        'type' => 'order',
                        'order_id' => (string) $order->id,
                        'order_reference' => $order->reference,
                    ],
                ],
                route('checkout.success', $order).'?session_id={CHECKOUT_SESSION_ID}',
                route('checkout.payment', $order),
                'Commande KaMa '.$order->reference
            );
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 502);
        }

        $order->update(['payment_method' => 'stripe']);

        return response()->json([
            'checkout_url' => $checkout['url'],
            'checkout_id' => $checkout['id'],
            'payment' => [
                'reference' => $order->reference,
                'amount' => (float) $order->amount,
                'currency' => 'EUR',
            ],
        ]);
    }

    private function prepareLomi(Order $order, LomiService $lomi)
    {
        abort_unless($lomi->isConfigured(), 503, 'lomi. n’est pas encore configuré.');

        $order->loadMissing('country');

        try {
            $session = $lomi->startCheckout(
                'order',
                $order->id,
                (float) $order->amount,
                [
                    'order_id' => (string) $order->id,
                    'order_reference' => $order->reference,
                ],
                [
                    'name' => $order->fullName(),
                    'email' => $order->email,
                    'phone' => $order->phone,
                    'country' => $order->country?->name,
                    'city' => $order->city,
                ],
                'Commande KaMa '.$order->reference,
                route('checkout.success', $order),
                route('checkout.payment', $order)
            );
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 502);
        }

        $order->update([
            'payment_method' => 'lomi',
            'transaction_id' => $session['checkout']->session_id,
        ]);

        return response()->json([
            'checkout_url' => $session['url'],
            'checkout_id' => $session['checkout']->session_id,
            'payment' => [
                'reference' => $order->reference,
                'amount' => $session['quote']['amount'],
                'currency' => $session['quote']['currency'],
                'amount_eur' => (float) $order->amount,
                'label' => $session['quote']['label'],
            ],
        ]);
    }

    public function verify(Order $order, LomiService $lomi)
    {
        if ($order->status === Order::STATUS_PAID) {
            return response()->json([
                'redirect' => route('checkout.success', $order),
                'message' => 'Paiement confirmé.',
            ]);
        }

        abort_unless($order->status === Order::STATUS_PENDING, 409, 'Cette commande ne peut plus être payée.');

        if ($order->payment_method === 'lomi') {
            $lomi->confirmLatestFor('order', $order->id);
        }

        $order->refresh();
        if ($order->status === Order::STATUS_PAID) {
            return response()->json([
                'redirect' => route('checkout.success', $order),
                'message' => 'Paiement confirmé.',
            ]);
        }

        return response()->json([
            'message' => 'Paiement en cours de confirmation…',
            'pending' => true,
        ], 202);
    }

    public function success(Order $order, LomiService $lomi)
    {
        if ($order->status === Order::STATUS_PENDING && $order->payment_method === 'lomi') {
            $lomi->confirmLatestFor('order', $order->id);
            $order->refresh();
        }

        $order->load(['items.book', 'country']);

        if ($order->status !== Order::STATUS_PAID) {
            return view('checkout.pending', compact('order'));
        }

        $downloads = $order->items
            ->filter(fn ($item) => $item->book && filled($item->book->file_path))
            ->map(fn ($item) => [
                'title' => $item->title,
                'type' => $item->book_type === 'audio' ? 'Livre audio' : 'Ebook',
                'url' => URL::temporarySignedRoute(
                    'checkout.download',
                    now()->addDays(14),
                    [
                        'order' => $order->reference,
                        'book' => $item->book_id,
                    ]
                ),
            ]);

        return view('checkout.success', compact('order', 'downloads'));
    }

    public function download(Request $request, Order $order, Book $book)
    {
        abort_unless($order->status === Order::STATUS_PAID, 404);
        abort_unless(
            $order->items()->where('book_id', $book->id)->exists(),
            404
        );
        abort_unless(filled($book->file_path) && Storage::disk('local')->exists($book->file_path), 404);

        $filename = $book->original_file_name ?: basename($book->file_path);

        return Storage::disk('local')->download($book->file_path, $filename);
    }

    private function userOwnsBook(int $userId, int $bookId): bool
    {
        return Payment::query()
            ->where('user_id', $userId)
            ->where('book_id', $bookId)
            ->where('type', 'purchase')
            ->where('status', 'success')
            ->exists();
    }
}
