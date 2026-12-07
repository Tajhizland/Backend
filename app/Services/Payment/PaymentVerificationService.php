<?php

namespace App\Services\Payment;

use App\Events\OrderPaidEvent;
use App\Exceptions\BreakException;
use App\Repositories\Order\OrderRepositoryInterface;
use App\Services\DigiPay\DigiPayService;
use App\Services\Order\OrderPaymentFinalizerInterface;
use App\Services\SnappPay\SnappPayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * بازگشت کاربر از درگاه: تایید تراکنش و نهایی‌کردن سفارش.
 *
 * در هر سه مسیر، نوشتن‌های دیتابیس داخل تراکنش‌اند و OrderPaidEvent عمداً بعد از
 * commit شلیک می‌شود؛ چون listenerهایش پیامک و نوتیفیکیشن می‌فرستند و نباید در
 * صورت rollback پیام رفته باشد.
 */
readonly class PaymentVerificationService
{
    public function __construct(
        private OrderRepositoryInterface       $orderRepository,
        private DigiPayService                 $digiPayService,
        private SnappPayService                $snappPayService,
        private OrderPaymentFinalizerInterface $orderPaymentFinalizer,
        private PaymentGatewayRouter           $gatewayRouter,
        private \App\Services\TorobPay\TorobPayService $torobPayService,
    )
    {
    }

    public function verifyOnline($request)
    {
        $gateway = $this->gatewayRouter->onlineGateway();
        $callback = $gateway->callbackParams($request);
        $gateway->verify($callback->trackId);

        return $this->complete($callback->orderId, $callback->trackId);
    }

    public function verifyDigipay($request)
    {
        $callback = $this->digiPayService->callbackParams($request);
        $this->digiPayService->verify($callback->trackId, $callback->orderId);

        return $this->complete($callback->orderId, $callback->trackId);
    }

    public function verifySnappPay($request)
    {
        try {
            DB::beginTransaction();

            $callback = $this->snappPayService->callbackParams($request);
            $order = $this->orderRepository->findOrFail($callback->orderId);

            $verify = $this->snappPayService->verify($order->payment_token);
            if ($verify["successful"] != true) {
                throw new BreakException("پرداخت ناموفق بود");
            }

            $this->snappPayService->settle($order->payment_token);

            // اسنپ‌پی کل مبلغ را خودش تسویه می‌کند، پس چیزی از کیف پول کم نمی‌شود
            $this->orderPaymentFinalizer->applyPayment($order, 0, $verify["response"]["transactionId"]);

            DB::commit();
            event(new OrderPaidEvent($order));

            return $callback->orderId;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            throw $e;
        }
    }

    public function snappPayEligible($amount)
    {
        // مبلغ از فرانت به تومان می‌آید و اسنپ‌پی مبلغ را به ریال می‌خواهد (× ۱۰)
        return $this->snappPayService->eligible($amount * 10);
    }

    public function verifyTorobPay($request): int
    {
        if ($request->input('state') !== 'OK' || !is_string($request->input('transactionId'))
            || !ctype_digit((string) $request->input('amount'))) {
            throw new BreakException('بازگشت پرداخت ترب‌پی معتبر نیست.');
        }
        [$id, $paidOrder] = DB::transaction(function () use ($request) {
            $order = \App\Models\Order::query()->where('torobpay_transaction_id', $request->input('transactionId'))
                ->where('payment_method', \App\Enums\PaymentGateway::TorobPay->value)->lockForUpdate()->firstOrFail();
            if (!$order->torobpay_payment_token || (int) $request->input('amount') !== (int) $order->torobpay_amount
                || (int) round($order->final_price * 10) !== (int) $order->torobpay_amount) {
                throw new BreakException('مبلغ پرداخت ترب‌پی مطابقت ندارد.');
            }
            // Repeated callbacks must not decrement stock, create transactions or send SMS twice.
            if (in_array((int) $order->status, [6, 7, 8, 9], true)) return [$order->id, null];
            if (!in_array((int) $order->status, [0, 3], true)) throw new BreakException('این سفارش قابل پرداخت نیست.');
            $this->torobPayService->confirm($order);
            $this->orderPaymentFinalizer->applyPayment($order, 0, $order->torobpay_transaction_id);
            return [$order->id, $order];
        });
        if ($paidOrder) DB::afterCommit(fn () => event(new OrderPaidEvent($paidOrder)));
        return $id;
    }

    /**
     * مشترکِ بازگشت موفق از زیبال و دیجی‌پی.
     */
    private function complete($orderId, $trackId)
    {
        $order = $this->orderRepository->findOrFail($orderId);

        DB::transaction(function () use ($order, $trackId) {
            $this->orderPaymentFinalizer->applyPayment($order, $order->use_wallet_price, $trackId);
        });

        event(new OrderPaidEvent($order));

        return 1;
    }
}
