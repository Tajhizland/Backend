<?php

namespace Tests\Feature;

use App\Http\Resources\OnHoldOrder\OnHoldOrderResource;
use App\Http\Resources\Order\OrderResource;
use App\Models\OnHoldOrder;
use App\Models\Order;
use App\Support\TehranDate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

class OrderTimezoneTest extends TestCase
{
    public function test_order_dates_show_the_same_tehran_day_across_midnight(): void
    {
        $instant = Carbon::parse('2026-12-06T22:30:00Z');
        $order = new Order();
        $order->setRawAttributes(['id' => 1, 'order_date' => $instant, 'created_at' => $instant,
            'updated_at' => $instant, 'delivery_date' => '2026-12-08']);
        $result = (new OrderResource($order))->toArray(Request::create('/'));
        $this->assertSame('1405/09/16 02:00:00', $result['order_date']);
        $this->assertSame($result['created_at'], $result['order_date']);
        $this->assertSame($result['updated_at'], $result['order_date']);
        $this->assertSame('1405/09/17', $result['delivery_date']);
        $this->assertSame(0, $instant->getOffset());
    }

    public function test_held_order_review_expiry_and_creation_use_tehran_without_changing_epoch(): void
    {
        $instant = Carbon::parse('2026-12-06T22:30:00Z');
        $held = new OnHoldOrder();
        $held->setRawAttributes(['id' => 1, 'order_id' => 1, 'status' => 1, 'expire_date' => $instant,
            'review_date' => $instant, 'created_at' => $instant, 'updated_at' => $instant]);
        $result = (new OnHoldOrderResource($held))->toArray(Request::create('/'));
        foreach (['expire_date', 'review_date', 'created_at', 'updated_at'] as $field) {
            $this->assertSame('1405/09/16 02:00:00', $result[$field]);
        }
        $this->assertSame($instant->timestamp, $result['expire_date_time']);
    }

    public function test_explicit_timezone_handles_timestamps_utc_objects_and_empty_dates(): void
    {
        $instant = Carbon::parse('2026-12-06T22:30:00Z');
        $this->assertSame('1405/09/16 02:00:00', TehranDate::format($instant->timestamp));
        $this->assertSame('1405/09/16 02:00:00', TehranDate::format('2026-12-07 02:00:00'));
        $this->assertNull(TehranDate::format(null));
        $this->assertNull(TehranDate::format(''));
    }
}
