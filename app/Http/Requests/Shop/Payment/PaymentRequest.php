<?php

namespace App\Http\Requests\Shop\Payment;

use Illuminate\Foundation\Http\FormRequest;

class PaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            "wallet" => ["nullable", "bool"],
            "code" => ["nullable" ],
            "gateway" => ["nullable" ],
            "shippingMethod" => ["nullable"] ,
            "shippingPrice" => ["nullable", "numeric", "min:0"]

        ];
    }

    public function authorize(): bool
    {
        return true;
    }
}
