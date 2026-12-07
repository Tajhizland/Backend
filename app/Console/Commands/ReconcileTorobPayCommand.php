<?php

namespace App\Console\Commands;

use App\Enums\PaymentGateway;
use App\Exceptions\BreakException;
use App\Models\Order;
use App\Services\Payment\PaymentVerificationService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

class ReconcileTorobPayCommand extends Command
{
    protected $signature = 'torobpay:reconcile';
    protected $description = 'تأیید پرداخت‌های ترب‌پی در صورت بازنگشتن مشتری به فروشگاه';

    public function handle(PaymentVerificationService $verification): int
    {
        $completed = 0;
        Order::query()->where('payment_method', PaymentGateway::TorobPay->value)
            ->whereIn('status', [0, 3])->whereNotNull('torobpay_payment_token')
            ->where('updated_at', '>=', now()->subHour())->chunkById(100, function ($orders) use ($verification, &$completed) {
                foreach ($orders as $order) {
                    try {
                        $verification->verifyTorobPay(new Request([
                            'state' => 'OK', 'transactionId' => $order->torobpay_transaction_id, 'amount' => (string) $order->torobpay_amount,
                        ]));
                        $completed++;
                    } catch (BreakException $e) {
                        // NEW/IPG and unpaid attempts are expected; keep checking during the callback window.
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });
        $this->info("{$completed} TorobPay payments reconciled.");
        return self::SUCCESS;
    }
}
