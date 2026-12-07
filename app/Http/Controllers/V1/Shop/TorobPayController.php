<?php

namespace App\Http\Controllers\V1\Shop;

use App\Http\Controllers\Controller;
use App\Services\Payment\PaymentVerificationService;
use App\Services\TorobPay\TorobPayService;
use Illuminate\Http\Request;

class TorobPayController extends Controller
{
    public function eligible(Request $request, TorobPayService $service)
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1', 'max:100000000']]);
        return $this->dataResponse($service->eligible((int) $data['amount'] * 10));
    }

    public function callback(Request $request, PaymentVerificationService $verification)
    {
        try {
            $orderId = $verification->verifyTorobPay($request);
            return redirect()->away('https://tajhizland.com/thank_you_page?order_id=' . $orderId);
        } catch (\Throwable $e) {
            report($e);
            return redirect()->away('https://tajhizland.com/failed_payment');
        }
    }
}
