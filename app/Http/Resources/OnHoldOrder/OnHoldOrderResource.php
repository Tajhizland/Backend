<?php

namespace App\Http\Resources\OnHoldOrder;

use App\Http\Resources\Order\OrderResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\TehranDate;

/** @mixin \App\Models\OnHoldOrder */
class OnHoldOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order' => new OrderResource($this->whenLoaded('order')),
            'status' => $this->status,
            'expire_date_time' => $this->expire_date,
            // تاریخ‌های خالی نباید به «الان» تبدیل شوند؛ Jalalian با ورودی null زمان جاری می‌دهد.
            'expire_date' => $this->expire_date ? TehranDate::format($this->expire_date) : null,
            'review_date' => $this->review_date ? TehranDate::format($this->review_date) : null,
            'created_at' => TehranDate::format($this->created_at),
            'updated_at' => TehranDate::format($this->updated_at),
        ];
    }
}
