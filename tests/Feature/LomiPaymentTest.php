<?php

namespace Tests\Feature;

use App\Models\LomiCheckout;
use App\Services\LomiService;
use App\Services\PaymentFulfillmentService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Flux lomi. avec API simulée (Http::fake) et livraison simulée.
 * Seule la table lomi_checkouts est créée : les autres migrations sont propres à MySQL.
 */
class LomiPaymentTest extends TestCase
{
    private const SANDBOX = 'https://sandbox.api.lomi.africa';

    /** @var list<array{0: array, 1: string, 2: ?string}> */
    private array $fulfilled = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_04_120000_create_lomi_checkouts_table.php',
        ]);

        config([
            'services.lomi.secret_key' => 'lomi_sk_test_123',
            'services.lomi.base_url' => null,
            'services.lomi.currency' => 'XOF',
        ]);

        $fulfillment = Mockery::mock(PaymentFulfillmentService::class);
        $fulfillment->shouldReceive('handlePaidCheckout')
            ->andReturnUsing(function (array $custom, string $transactionId, ?string $method) {
                $this->fulfilled[] = [$custom, $transactionId, $method];

                return ['ok' => true, 'redirect' => 'https://kama.test/merci', 'message' => 'Paiement confirmé.'];
            });
        $this->app->instance(PaymentFulfillmentService::class, $fulfillment);
    }

    private function fakeLomi(string $status = 'completed', float $amount = 6560): void
    {
        Http::fake([
            self::SANDBOX.'/checkout-sessions' => Http::response([
                'checkout_session_id' => 'cs_TEST123',
                'checkout_url' => 'https://pay.lomi.africa/cs_TEST123',
                'status' => 'open',
            ], 201),
            self::SANDBOX.'/checkout-sessions/cs_TEST123' => Http::response([
                'checkout_session_id' => 'cs_TEST123',
                'status' => $status,
                'amount' => $amount,
                'currency_code' => 'XOF',
            ]),
            self::SANDBOX.'/transactions/*' => Http::response([
                'transaction_id' => 'tx_1',
                'status' => 'completed',
                'metadata' => [],
            ]),
        ]);
    }

    private function start(): array
    {
        return app(LomiService::class)->startCheckout(
            'order',
            42,
            10.00,
            ['order_id' => '42', 'order_reference' => 'ORD-ABC'],
            ['name' => 'Ada Test', 'email' => 'ada@example.test', 'phone' => '+22900000000'],
            'Commande KaMa ORD-ABC',
            'https://kama.test/commande/42/succes',
            'https://kama.test/commande/42/paiement'
        );
    }

    public function test_quote_uses_fixed_cfa_parity(): void
    {
        $quote = app(LomiService::class)->quote(10);

        $this->assertSame(6560.0, $quote['amount']);
        $this->assertSame('XOF', $quote['currency']);
        $this->assertSame('6 560 FCFA', $quote['label']);
    }

    public function test_start_checkout_sends_expected_payload(): void
    {
        $this->fakeLomi();

        $session = $this->start();

        $this->assertSame('https://pay.lomi.africa/cs_TEST123', $session['url']);
        $this->assertSame('cs_TEST123', $session['checkout']->session_id);

        Http::assertSent(function (HttpRequest $request) use ($session) {
            return $request->method() === 'POST'
                && $request->url() === self::SANDBOX.'/checkout-sessions'
                && $request->header('X-API-KEY')[0] === 'lomi_sk_test_123'
                && $request['amount'] == 6560
                && $request['currency_code'] === 'XOF'
                && $request['metadata']['type'] === 'order'
                && $request['metadata']['kama_ref'] === $session['checkout']->reference
                && $request['success_url'] === route('lomi.return', $session['checkout']);
        });
    }

    public function test_confirm_fulfills_once_when_paid(): void
    {
        $this->fakeLomi('completed');
        $checkout = $this->start()['checkout'];

        $lomi = app(LomiService::class);
        $this->assertTrue($lomi->confirm($checkout)['ok']);
        $this->assertTrue($lomi->confirm($checkout->fresh())['ok']);

        $this->assertCount(1, $this->fulfilled);
        [$custom, $transactionId, $method] = $this->fulfilled[0];
        $this->assertSame('order', $custom['type']);
        $this->assertSame('ORD-ABC', $custom['order_reference']);
        $this->assertSame('cs_TEST123', $transactionId);
        $this->assertSame('lomi', $method);
        $this->assertSame(LomiCheckout::STATUS_COMPLETED, $checkout->fresh()->status);
    }

    public function test_confirm_does_not_fulfill_open_session(): void
    {
        $this->fakeLomi('open');
        $checkout = $this->start()['checkout'];

        $this->assertFalse(app(LomiService::class)->confirm($checkout)['ok']);
        $this->assertCount(0, $this->fulfilled);
    }

    public function test_confirm_rejects_amount_mismatch(): void
    {
        $this->fakeLomi('completed', 100);
        $checkout = $this->start()['checkout'];

        $this->assertFalse(app(LomiService::class)->confirm($checkout)['ok']);
        $this->assertCount(0, $this->fulfilled);
    }

    public function test_webhook_triggers_server_side_verification(): void
    {
        $this->fakeLomi('completed');
        $checkout = $this->start()['checkout'];

        $this->postJson('/webhooks/lomi', [
            'event' => 'PAYMENT_SUCCEEDED',
            'data' => [
                'transaction_id' => 'tx_1',
                'metadata' => ['kama_ref' => $checkout->reference],
            ],
        ])->assertOk()->assertJson(['status' => 'completed']);

        $this->assertCount(1, $this->fulfilled);
        $this->assertSame('tx_1', $this->fulfilled[0][1]);
    }

    public function test_return_route_redirects_after_confirmation(): void
    {
        $this->fakeLomi('completed');
        $checkout = $this->start()['checkout'];

        $this->get(route('lomi.return', $checkout))
            ->assertRedirect('https://kama.test/merci');
    }

    public function test_return_route_sends_back_to_payment_page_when_expired(): void
    {
        $this->fakeLomi('expired');
        $checkout = $this->start()['checkout'];

        $this->get(route('lomi.return', $checkout))
            ->assertRedirect('https://kama.test/commande/42/paiement');
        $this->assertSame(LomiCheckout::STATUS_EXPIRED, $checkout->fresh()->status);
    }
}
