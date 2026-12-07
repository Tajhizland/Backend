<?php

namespace Tests\Feature;

use App\Enums\PaymentGateway;
use App\Events\OrderPaidEvent;
use App\Exceptions\BreakException;
use App\Models\Gateway;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Repositories\Order\OrderRepositoryInterface;
use App\Services\DigiPay\DigiPayService;
use App\Services\Order\OrderPaymentFinalizerInterface;
use App\Services\Payment\PaymentGatewayRouter;
use App\Services\Payment\PaymentVerificationService;
use App\Services\RequestLog\RequestLogServiceInterface;
use App\Services\SnappPay\SnappPayService;
use App\Services\TorobPay\TorobPayService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class TorobPayTest extends TestCase
{
    private TorobPayService $service;
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Cache::flush();
        config(['Gateway.torobpay' => [
            'enabled' => true, 'API_BASE_URL' => 'https://cpg.torobpay.com', 'client_id' => 'client',
            'client_secret' => 'secret', 'username' => 'merchant', 'password' => 'password',
            'ORDER_CALLBACK_URL' => 'https://shop.test/api/v1/payment/torobpay',
        ]]);
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); });
        Schema::create('order_items', function (Blueprint $t) { $t->id(); $t->integer('count'); $t->integer('final_price'); });
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->integer('status')->default(0); $t->integer('payment_method')->default(5);
            $t->integer('final_price')->default(20000); $t->integer('delivery_price')->default(0); $t->integer('off')->default(0);
            $t->integer('user_id')->nullable(); $t->integer('order_info_id')->nullable(); $t->timestamps();
        });
        Schema::create('gateways', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->integer('status'); $t->integer('extra_price')->default(0); $t->string('description')->nullable(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('username'); $t->timestamps(); });
        Schema::create('cities', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('provinces', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('order_infos', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('last_name'); $t->string('mobile'); $t->string('address');
            $t->string('zip_code'); $t->integer('city_id'); $t->integer('province_id');
        });
        Schema::create('coupon_users', function (Blueprint $t) { $t->id(); $t->integer('order_id'); });
        $migration = require database_path('migrations/2026_12_06_000001_add_torobpay_gateway.php');
        $migration->up();
        DB::table('gateways')->where('id', 5)->update(['status' => 1]);
        $logger = Mockery::mock(RequestLogServiceInterface::class);
        $logger->shouldReceive('log')->andReturnUsing(function (...$args) { $this->logs[] = $args; });
        $this->service = new TorobPayService($logger);
        Http::preventStrayRequests();
    }

    private function fake(array $responses): void
    {
        Http::fake(function ($request) use (&$responses) {
            if (str_ends_with($request->url(), '/oauth/token')) return Http::response(['access_token' => 'private-oauth-token']);
            foreach ($responses as $part => &$list) {
                if (str_contains($request->url(), $part)) {
                    $next = count($list) > 1 ? array_shift($list) : $list[0];
                    return Http::response($next, ($next['successful'] ?? true) ? 200 : 400);
                }
            }
            throw new \RuntimeException('Unexpected request: ' . $request->url());
        });
    }

    private function response(array $data): array { return ['successful' => true, 'response' => $data]; }

    private function order(): Order
    {
        $order = new Order(['status' => 0, 'payment_method' => 5, 'final_price' => 20000,
            'torobpay_transaction_id' => 'merchant-attempt', 'torobpay_payment_token' => 'private-payment-token', 'torobpay_amount' => 200000]);
        $order->save();
        return $order;
    }

    private function remoteStatus(string $status, int $amount = 200000, string $transaction = 'merchant-attempt'): array
    {
        return $this->response(['status' => $status, 'amount' => $amount, 'transactionId' => $transaction]);
    }

    private function verification(): PaymentVerificationService
    {
        $finalizer = Mockery::mock(OrderPaymentFinalizerInterface::class);
        $finalizer->shouldReceive('applyPayment')->once()->withArgs(fn ($order, $wallet, $track) => $wallet === 0 && $track === 'merchant-attempt')
            ->andReturnUsing(function ($order) { $order->status = 6; $order->save(); });
        return new PaymentVerificationService(
            Mockery::mock(OrderRepositoryInterface::class), Mockery::mock(DigiPayService::class), Mockery::mock(SnappPayService::class),
            $finalizer, Mockery::mock(PaymentGatewayRouter::class), $this->service,
        );
    }

    public function test_auth_uses_json_basic_auth_and_cached_token_without_logging_secrets(): void
    {
        $this->fake(['/eligible' => [$this->response(['eligible' => true])]]);
        $this->assertTrue($this->service->eligible(200000)['eligible']);
        $this->service->eligible(300000);
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/oauth/token') && $r->hasHeader('Content-Type', 'application/json')
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('client:secret')) && $r['username'] === 'merchant' && !isset($r['grant_type']));
        $this->assertStringNotContainsString('private-oauth-token', json_encode($this->logs));
        $this->assertStringNotContainsString('password', json_encode($this->logs));
    }

    public function test_disabled_or_unconfigured_gateway_never_calls_provider(): void
    {
        DB::table('gateways')->where('id', 5)->update(['status' => 0]);
        $this->assertFalse($this->service->eligible(200000)['eligible']);
        DB::table('gateways')->where('id', 5)->update(['status' => 1]);
        config(['Gateway.torobpay.client_secret' => null]);
        $this->assertFalse($this->service->eligible(200000)['eligible']);
        Http::assertNothingSent();
    }

    public function test_cart_total_uses_frozen_per_unit_fee_shipping_and_coupon_in_rial(): void
    {
        $order = $this->order(); $order->off = 1000; $order->delivery_price = 2000;
        $product = new Product(['name' => 'کالا']); $product->setRelation('categories', collect());
        $item = new OrderItem(['id' => 10, 'count' => 2, 'final_price' => 10500]); $item->setRelation('product', $product);
        $payload = $this->service->paymentData($order, [$item], 220000);
        $this->assertSame('ONLINE_CREDIT', $payload['paymentMethodTypeDto']);
        $this->assertSame(230000, $payload['cartList'][0]['totalAmount']);
        $this->assertSame(105000, $payload['cartList'][0]['cartItems'][0]['amount']);
        $this->assertSame(0, $payload['cartList'][0]['cartItems'][0]['commissionType']);
        $this->assertSame(10000, $payload['discountAmount']);
        $this->expectException(BreakException::class);
        $this->service->paymentData($order, [$item], 220001);
    }

    public function test_verify_then_settle_finalizes_once_even_with_duplicate_browser_callbacks(): void
    {
        Event::fake([OrderPaidEvent::class]); $order = $this->order();
        $this->fake(['/status' => [$this->remoteStatus('PENDING'), $this->remoteStatus('VERIFY'), $this->remoteStatus('SETTLE')],
            '/verify' => [$this->response(['transactionId' => 'merchant-attempt'])], '/settle' => [$this->response(['transactionId' => 'merchant-attempt'])]]);
        $verification = $this->verification();
        $request = new Request(['state' => 'OK', 'transactionId' => 'merchant-attempt', 'amount' => '200000']);
        $this->assertSame($order->id, $verification->verifyTorobPay($request));
        $this->assertSame($order->id, $verification->verifyTorobPay($request));
        Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
        $this->assertSame(6, $order->fresh()->status);
        Http::assertSentCount(6);
    }

    public function test_already_settled_remote_payment_recovers_without_repeating_remote_writes(): void
    {
        $order = $this->order(); $this->fake(['/status' => [$this->remoteStatus('SETTLE')]]);
        $this->service->confirm($order);
        Http::assertSentCount(2);
    }

    public function test_settle_failure_never_marks_an_order_paid(): void
    {
        $order = $this->order();
        $this->fake(['/status' => [$this->remoteStatus('VERIFY')], '/settle' => [['successful' => false, 'error' => ['code' => 1053]]]]);
        try { $this->service->confirm($order); $this->fail('Settlement must succeed'); }
        catch (BreakException) { $this->assertSame(0, $order->fresh()->status); }
    }

    public function test_forged_remote_amount_or_transaction_is_rejected(): void
    {
        $order = $this->order(); $this->fake(['/status' => [$this->remoteStatus('SETTLE', 199999)]]);
        $this->expectException(BreakException::class); $this->service->confirm($order);
    }

    public function test_update_of_a_coupon_order_is_rejected_before_provider_call(): void
    {
        $order = $this->order(); DB::table('coupon_users')->insert(['order_id' => $order->id]);
        $this->expectException(BreakException::class); $this->service->update($order->id, [], 100000);
        Http::assertNothingSent();
    }

    public function test_update_cannot_increase_amount(): void
    {
        $order = $this->order(); $this->fake(['/status' => [$this->remoteStatus('SETTLE')]]);
        $this->expectException(BreakException::class); $this->service->update($order->id, [], 200010);
    }

    public function test_rejected_browser_callback_does_not_call_provider(): void
    {
        $this->order();
        $verification = new PaymentVerificationService(
            Mockery::mock(OrderRepositoryInterface::class), Mockery::mock(DigiPayService::class), Mockery::mock(SnappPayService::class),
            Mockery::mock(OrderPaymentFinalizerInterface::class), Mockery::mock(PaymentGatewayRouter::class), $this->service,
        );
        $this->expectException(BreakException::class);
        $verification->verifyTorobPay(new Request(['state' => 'FAILED', 'transactionId' => 'merchant-attempt', 'amount' => '200000']));
    }
    public function test_request_sends_mandatory_customer_data_and_reuses_pending_token(): void
    {
        DB::table('users')->insert(['id' => 1, 'username' => '09121111111']);
        DB::table('cities')->insert(['id' => 1, 'name' => 'تهران']);
        DB::table('provinces')->insert(['id' => 1, 'name' => 'تهران']);
        DB::table('order_infos')->insert(['id' => 1, 'name' => 'علی', 'last_name' => 'رضایی', 'mobile' => '09122222222',
            'address' => 'خیابان آزمایشی', 'zip_code' => '1234567890', 'city_id' => 1, 'province_id' => 1]);
        $order = $this->order();
        $order->forceFill(['torobpay_transaction_id' => null, 'torobpay_payment_token' => null, 'torobpay_amount' => null,
            'user_id' => 1, 'order_info_id' => 1])->save();
        $product = (new Product())->forceFill(['allow_torobpay' => 1, 'name' => 'کالا']);
        $product->setRelation('categories', collect());
        $item = (new OrderItem())->forceFill(['id' => 10, 'count' => 1, 'final_price' => 20000]);
        $item->setRelation('product', $product);
        $this->fake(['/eligible' => [$this->response(['eligible' => true])],
            '/token' => [$this->response(['paymentToken' => 'new-private-token', 'paymentPageUrl' => 'https://cpg.torobpay.com/pay/test'])],
            '/status' => [$this->response(['status' => 'PENDING'])]]);
        $this->assertSame('https://cpg.torobpay.com/pay/test', $this->service->request($order->id, [$item], 200000));
        $this->assertSame('https://cpg.torobpay.com/pay/test', $this->service->request($order->id, [$item], 200000));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payment/v1/token') && $r['amount'] === 200000
            && $r['registration_phone_number'] === '09121111111' && $r['mobile'] === '09122222222'
            && $r['customer_full_name'] === 'علی رضایی' && $r['province'] === 'تهران' && $r['city'] === 'تهران'
            && $r['postalCode'] === '1234567890' && $r['paymentMethodTypeDto'] === 'ONLINE_CREDIT');
        $this->assertSame('new-private-token', $order->fresh()->torobpay_payment_token);
        $this->assertStringNotContainsString('new-private-token', json_encode($this->logs));
        $this->assertStringNotContainsString('09122222222', json_encode($this->logs));
        Http::assertSentCount(5);
    }

    public function test_product_flag_is_enforced_on_server(): void
    {
        $item = new OrderItem(); $item->setRelation('product', new Product(['allow_torobpay' => 0]));
        $this->expectException(BreakException::class);
        $this->service->request(1, [$item], 200000);
    }

    public function test_update_of_settled_order_decreases_amount_and_persists_provider_amount(): void
    {
        $order = $this->order(); $order->final_price = 10000; $order->save();
        $product = new Product(['name' => 'کالا']); $product->setRelation('categories', collect());
        $item = (new OrderItem())->forceFill(['id' => 10, 'count' => 1, 'final_price' => 10000]); $item->setRelation('product', $product);
        $this->fake(['/status' => [$this->remoteStatus('SETTLE')], '/update' => [$this->response(['transactionId' => 'merchant-attempt'])]]);
        $this->service->update($order->id, [$item], 100000);
        $this->assertSame(100000, $order->fresh()->torobpay_amount);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/update') && $r['amount'] === 100000 && $r['paymentToken'] === 'private-payment-token');
    }

    public function test_cancel_settled_and_revert_unsettled_payments_use_distinct_endpoints(): void
    {
        $order = $this->order();
        $this->fake(['/status' => [$this->remoteStatus('SETTLE'), $this->remoteStatus('VERIFY')],
            '/cancel' => [$this->response(['transactionId' => 'merchant-attempt'])], '/revert' => [$this->response(['transactionId' => 'merchant-attempt'])]]);
        $this->service->cancel($order->id); $this->service->cancel($order->id);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/cancel'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/revert'));
    }

    public function test_migration_creates_disabled_gateway_and_rolls_back_its_fields(): void
    {
        DB::table('gateways')->where('id', 5)->update(['status' => 0]);
        $migration = require database_path('migrations/2026_12_06_000001_add_torobpay_gateway.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('products', 'allow_torobpay'));
        $migration->up();
        $this->assertSame(0, DB::table('gateways')->where('id', 5)->value('status'));
        $this->assertTrue(PaymentGateway::TorobPay->isCreditProvider());
    }

    public function test_torobpay_fee_matches_new_order_and_held_order_without_changing_cash_or_snappay(): void
    {
        $price = (object) ['price' => 10001];
        $product = (object) ['torobpay_extra_price' => 7, 'snappay_extra_price' => 4, 'digipay_extra_price' => 10];
        $color = (object) ['id' => 11, 'product_id' => 1, 'price' => $price, 'product' => $product,
            'activeDiscountItem' => collect([(object) ['discount_price' => 9000]]), 'delivery_delay' => 0];
        $cartItem = (object) ['product_color_id' => 11, 'guaranty_id' => 1, 'count' => 3, 'productColor' => $color];
        $prices = Mockery::mock(\App\Repositories\Price\PriceRepositoryInterface::class);
        $prices->shouldReceive('findByProductColorId')->with(11)->andReturn($price);
        $colors = Mockery::mock(\App\Repositories\ProductColor\ProductColorRepositoryInterface::class);
        $colors->shouldReceive('findOrFail')->with(11)->andReturn($color);
        $guaranty = Mockery::mock(\App\Services\Guaranty\GuarantyServiceInterface::class);
        $guaranty->shouldReceive('find')->with(1)->andReturn((object) ['free' => false]);
        $guaranty->shouldReceive('calculatePrice')->with(10001.0)->andReturn(1001.1);
        $orderItems = Mockery::mock(\App\Repositories\OrderItem\OrderItemRepositoryInterface::class);
        $orderItems->shouldReceive('createOrderItem')->once()->with(1, 1, 11, 3, 10001, 0, 11772, 1, 1001, 0, 770);
        $cartService = new \App\Services\CartItem\CartItemService($prices, $colors, $orderItems,
            Mockery::mock(\App\Repositories\Cart\CartRepositoryInterface::class), $guaranty,
            Mockery::mock(\App\Repositories\CartItem\CartItemRepositoryInterface::class));
        $this->assertSame(35316, $cartService->calculatePrice([$cartItem], false, false, true)['totalItemPrice']);
        $this->assertSame(34326, $cartService->calculatePrice([$cartItem], false, true)['totalItemPrice']);
        $this->assertEqualsWithDelta(30003.3, $cartService->calculatePrice([$cartItem])['totalItemPrice'], 0.001);
        $cartService->convertCartItemToOrderItem([$cartItem], 1, true, false, true);

        $held = (object) ['price' => 10001, 'discount' => 1001, 'guaranty_price' => 1001,
            'count' => 3, 'final_price' => 11772, 'torobpay_fee' => 770, 'product' => $product];
        $reflection = new \ReflectionClass(\App\Services\Payment\OnHoldPaymentService::class);
        $heldService = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('frozenItemsPrice');
        $this->assertSame(35316, $method->invoke($heldService, [$held], true, true)['totalItemPrice']);
        $this->assertSame(30003, $method->invoke($heldService, [$held])['totalItemPrice']);
        $this->assertSame(35316, $method->invoke($heldService, [$held], true, true)['totalItemPrice']);
    }

    public function test_reconciliation_finalizes_a_missing_callback_and_does_not_repeat_it(): void
    {
        Event::fake([OrderPaidEvent::class]); $this->order();
        $this->fake(['/status' => [$this->remoteStatus('SETTLE')]]);
        $this->app->instance(PaymentVerificationService::class, $this->verification());
        $this->artisan('torobpay:reconcile')->expectsOutput('1 TorobPay payments reconciled.')->assertSuccessful();
        $this->artisan('torobpay:reconcile')->expectsOutput('0 TorobPay payments reconciled.')->assertSuccessful();
        Event::assertDispatchedTimes(OrderPaidEvent::class, 1);
    }

}
