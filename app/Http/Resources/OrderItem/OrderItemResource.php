<?php

namespace App\Http\Resources\OrderItem;

use App\Http\Resources\Guaranty\GuarantyResource;
use App\Http\Resources\Order\OrderResource;
use App\Http\Resources\Product\ProductResource;
use App\Http\Resources\ProductColor\ProductColorResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\TehranDate;

/** @mixin \App\Models\OrderItem */
class OrderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'count' => $this->count,
            'price' => $this->price,
            'final_price' => $this->final_price,
            'created_at' => TehranDate::format($this->created_at),
            'updated_at' => TehranDate::format($this->updated_at),

            'product_id' => $this->product_id,
            // A held order keeps its original discount for gateway retries; expose only what was applied.
            'discount' => max(0, min($this->discount, $this->price + $this->guaranty_price + ($this->snappay_fee ?? 0) + ($this->torobpay_fee ?? 0) - $this->final_price)),
            'product_color_id' => $this->product_color_id,
            'order_id' => $this->order_id,
            'guaranty_id' => $this->guaranty_id,
            'guaranty_price' => $this->guaranty_price,

            'guaranty' => new GuarantyResource($this->whenLoaded('guaranty')),
            'order' => new OrderResource($this->whenLoaded('order')),
            'product' => new ProductResource($this->whenLoaded('product')),
            'productColor' => new ProductColorResource($this->whenLoaded('productColor')),
        ];
    }
}
