<?php

namespace App\Services\TorobPay;

use App\Enums\PaymentGateway;
use App\Exceptions\BreakException;
use App\Models\Gateway;
use App\Models\Order;
use App\Services\RequestLog\RequestLogServiceInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TorobPayService
{
    public function __construct(private readonly RequestLogServiceInterface $requestLogService) {}

    public function available(): bool
    {
        foreach (['client_id', 'client_secret', 'username', 'password'] as $key) {
            if (!config("Gateway.torobpay.$key")) return false;
        }
        return (bool) config('Gateway.torobpay.enabled')
            && Gateway::query()->whereKey(PaymentGateway::TorobPay->value)->where('status', 1)->exists();
    }

    private function accessToken(): string
    {
        $identity = implode('|', array_map(fn ($key) => (string) config("Gateway.torobpay.$key"),
            ['API_BASE_URL', 'client_id', 'client_secret', 'username', 'password']));
        return Cache::remember('torobpay.oauth.' . hash('sha256', $identity), 3300, function () {
            $response = Http::acceptJson()->asJson()->timeout(20)->connectTimeout(10)
                ->withBasicAuth(config('Gateway.torobpay.client_id'), config('Gateway.torobpay.client_secret'))
                ->post($this->baseUrl() . '/api/online/v1/oauth/token', [
                    'username' => config('Gateway.torobpay.username'), 'password' => config('Gateway.torobpay.password'),
                ]);
            // Authentication responses contain credentials; never persist their bodies or headers.
            if (!$response->successful() || !is_string($response->json('access_token')) || !$response->json('access_token')) {
                throw new BreakException('ارتباط با ترب‌پی برقرار نشد.');
            }
            return $response->json('access_token');
        });
    }

    private function baseUrl(): string
    {
        return rtrim(config('Gateway.torobpay.API_BASE_URL'), '/');
    }

    public function api(string $operation, array $data, string $method = 'post'): array
    {
        $path = $operation === 'eligible' ? '/api/online/offer/v1/eligible' : "/api/online/payment/v1/$operation";
        $response = Http::acceptJson()->asJson()->withToken($this->accessToken())
            ->timeout(30)->connectTimeout(10)->{$method}($this->baseUrl() . $path, $data);
        // Keep useful audit information without exposing payment tokens, customer addresses or mobile numbers.
        $this->requestLogService->log("torobpay.$operation", [
            'amount' => $data['amount'] ?? null, 'transactionId' => $data['transactionId'] ?? null,
        ], ['status' => $response->status(), 'successful' => $response->json('successful'), 'errorCode' => $response->json('error.code')]);
        if (!$response->successful() || $response->json('successful') !== true || !is_array($response->json('response'))) {
            throw new BreakException('عملیات ترب‌پی انجام نشد. لطفاً وضعیت پرداخت را بررسی و دوباره تلاش کنید.');
        }
        return $response->json('response');
    }

    public function eligible(int $amountRial): array
    {
        if (!$this->available()) return ['eligible' => false];
        try {
            return $this->api('eligible', ['amount' => $amountRial], 'get');
        } catch (\Throwable $e) {
            report($e);
            return ['eligible' => false];
        }
    }

    public function assertAllowed(iterable $items): void
    {
        if (!$this->available()) throw new BreakException('درگاه ترب‌پی فعال نیست.');
        foreach ($items as $item) {
            if ((int) ($item->product?->allow_torobpay ?? 0) !== 1) {
                throw new BreakException('پرداخت با ترب‌پی برای بعضی از محصولات این سفارش فعال نیست.');
            }
        }
    }

    /** Prices are frozen per unit in toman; API amounts are integers in rial. */
    public function paymentData(Order $order, iterable $items, int $amountRial): array
    {
        $cartItems = [];
        $sum = 0;
        foreach ($items as $item) {
            $unit = (int) round($item->final_price * 10);
            $cartItems[] = [
                'id' => (string) $item->id, 'name' => $item->product->name, 'count' => (int) $item->count,
                'amount' => $unit, 'category' => $item->product->categories->first()?->name ?? 'کالا', 'commissionType' => 0,
            ];
            $sum += $unit * $item->count;
        }
        $shipping = (int) round($order->delivery_price * 10);
        $discount = (int) round($order->off * 10);
        if (!$cartItems || $amountRial <= 0 || $sum + $shipping - $discount !== $amountRial) {
            throw new BreakException('مبلغ سبد خرید ترب‌پی با مبلغ قابل پرداخت مطابقت ندارد.');
        }
        return [
            'amount' => $amountRial, 'discountAmount' => $discount, 'externalSourceAmount' => 0,
            'paymentMethodTypeDto' => 'ONLINE_CREDIT', 'transactionId' => $order->torobpay_transaction_id,
            'cartList' => [[
                'cartId' => (string) $order->id, 'isShipmentIncluded' => true, 'isTaxIncluded' => true,
                'shippingAmount' => $shipping, 'taxAmount' => 0, 'totalAmount' => $sum + $shipping, 'cartItems' => $cartItems,
            ]],
        ];
    }

    public function request($orderId, $orderItems, $amountRial): string
    {
        $this->assertAllowed($orderItems);
        $eligible = $this->eligible((int) $amountRial);
        if (($eligible['eligible'] ?? false) !== true) throw new BreakException('این سفارش واجد شرایط پرداخت با ترب‌پی نیست.');

        $result = DB::transaction(function () use ($orderId, $orderItems, $amountRial) {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            if (PaymentGateway::normalize($order->payment_method) !== PaymentGateway::TorobPay
                || !in_array((int) $order->status, [0, 3], true)
                || (int) round($order->final_price * 10) !== (int) $amountRial || $order->use_wallet_price > 0) {
                throw new BreakException('این سفارش قابل پرداخت با ترب‌پی نیست.');
            }
            if ($order->torobpay_payment_token) {
                $status = $this->status($order->torobpay_payment_token);
                if (($status['status'] ?? '') !== 'REVERT') {
                    if ($status['status'] === 'PENDING' && (int) $order->torobpay_amount === (int) $amountRial && $order->torobpay_payment_url) {
                        return $order->torobpay_payment_url;
                    }
                    throw new BreakException('این سفارش پرداخت در جریان دارد؛ ابتدا وضعیت پرداخت قبلی را مشخص کنید.');
                }
                $order->torobpay_payment_token = null;
                $order->torobpay_payment_url = null;
                $order->torobpay_transaction_id = null;
            }
            if ($order->torobpay_transaction_id && !$order->torobpay_payment_token && (int) $order->torobpay_amount !== (int) $amountRial) {
                throw new BreakException('ابتدا وضعیت درخواست قبلی ترب‌پی را مشخص کنید.');
            }
            // Reuse the same merchant attempt after an ambiguous token response.
            if (!$order->torobpay_transaction_id || $order->torobpay_payment_token) {
                $order->torobpay_transaction_id = (string) Str::uuid();
            }
            $data = $this->paymentData($order, $orderItems, (int) $amountRial);
            $info = $order->orderInfo;
            $data += [
                'returnURL' => config('Gateway.torobpay.ORDER_CALLBACK_URL'),
                'mobile' => (string) $info->mobile, 'address' => (string) $info->address,
                'postalCode' => (string) $info->zip_code, 'customer_full_name' => trim($info->name . ' ' . $info->last_name),
                'city' => (string) $info->city?->name, 'province' => (string) $info->province?->name,
                'registration_phone_number' => (string) $order->user->username,
            ];
            foreach (['returnURL', 'address', 'postalCode', 'customer_full_name', 'city', 'province', 'registration_phone_number'] as $key) {
                if ($data[$key] === '') throw new BreakException('لطفاً اطلاعات کامل گیرنده و آدرس را برای پرداخت با ترب‌پی وارد کنید.');
            }
            $order->torobpay_amount = (int) $amountRial;
            $order->save();
            try {
                $result = $this->api('token', $data);
            } catch (\Throwable $e) {
                // Commit the attempt ID even on a timeout; a retry must not create another purchase.
                return $e;
            }
            $url = $result['paymentPageUrl'] ?? '';
            if (empty($result['paymentToken']) || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                return new BreakException('پاسخ درگاه ترب‌پی معتبر نیست.');
            }
            $order->torobpay_payment_token = $result['paymentToken'];
            $order->torobpay_payment_url = $url;
            $order->torobpay_amount = (int) $amountRial;
            $order->save();
            return $url;
        });
        if ($result instanceof \Throwable) throw $result;
        return $result;
    }

    public function status(string $token): array
    {
        return $this->api('status', ['paymentToken' => $token], 'get');
    }

    /** The caller holds the order lock. Never trust a browser callback alone. */
    public function confirm(Order $order): void
    {
        $token = $order->torobpay_payment_token;
        $status = $this->status($token);
        $this->assertMatches($order, $status);
        if ($status['status'] === 'PENDING') {
            try {
                $this->api('verify', ['paymentToken' => $token]);
            } catch (BreakException|ConnectionException $e) {
                // A timeout may happen after a successful remote write. Reconcile before retrying.
                $status = $this->status($token);
                if (!in_array($status['status'] ?? '', ['VERIFY', 'SETTLE'], true)) throw $e;
            }
            $status = $this->status($token);
            $this->assertMatches($order, $status);
        }
        if ($status['status'] === 'VERIFY') {
            try {
                $this->api('settle', ['paymentToken' => $token]);
            } catch (BreakException|ConnectionException $e) {
                $status = $this->status($token);
                if (($status['status'] ?? '') !== 'SETTLE') throw $e;
            }
            $status = $this->status($token);
            $this->assertMatches($order, $status);
        }
        if ($status['status'] !== 'SETTLE') throw new BreakException('پرداخت ترب‌پی نهایی نشده است.');
    }

    private function assertMatches(Order $order, array $status): void
    {
        if (($status['transactionId'] ?? null) !== $order->torobpay_transaction_id
            || !isset($status['amount']) || (int) $status['amount'] !== (int) $order->torobpay_amount) {
            throw new BreakException('مبلغ یا شناسه پرداخت ترب‌پی مطابقت ندارد.');
        }
    }

    public function update($orderId, $items, $amountRial): void
    {
        $order = Order::findOrFail($orderId);
        if ($order->off > 0 || DB::table('coupon_users')->where('order_id', $orderId)->exists()) {
            throw new BreakException('ترب‌پی اجازه ویرایش سفارش دارای کد تخفیف را نمی‌دهد.');
        }
        $status = $this->status($order->torobpay_payment_token);
        $this->assertMatches($order, $status);
        if ($status['status'] !== 'SETTLE' || $amountRial <= 0 || $amountRial >= $status['amount']) {
            throw new BreakException('ویرایش سفارش ترب‌پی فقط با کاهش مبلغ سفارش تسویه‌شده ممکن است.');
        }
        $data = $this->paymentData($order, $items, (int) $amountRial);
        $data['paymentToken'] = $order->torobpay_payment_token;
        try {
            $this->api('update', $data);
        } catch (BreakException|ConnectionException $e) {
            $updated = $this->status($order->torobpay_payment_token);
            if (($updated['transactionId'] ?? null) !== $order->torobpay_transaction_id
                || ($updated['status'] ?? '') !== 'SETTLE' || (int) ($updated['amount'] ?? 0) !== (int) $amountRial) throw $e;
        }
        $order->torobpay_amount = (int) $amountRial;
        $order->save();
    }

    public function revert(string $token): array
    {
        return $this->api('revert', ['paymentToken' => $token]);
    }

    public function cancel($orderId): void
    {
        $order = Order::findOrFail($orderId);
        $status = $this->status($order->torobpay_payment_token);
        $this->assertMatches($order, $status);
        if ($status['status'] === 'REVERT') return;
        try {
            if ($status['status'] === 'SETTLE') $this->api('cancel', ['paymentToken' => $order->torobpay_payment_token]);
            else $this->revert($order->torobpay_payment_token);
        } catch (BreakException|ConnectionException $e) {
            $reverted = $this->status($order->torobpay_payment_token);
            $this->assertMatches($order, $reverted);
            if (($reverted['status'] ?? '') !== 'REVERT') throw $e;
        }
    }
}
