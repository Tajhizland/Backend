<?php

namespace App\Repositories\OrderItem;

use App\Models\OrderItem;
use App\Repositories\Base\BaseRepository;
use Illuminate\Support\Facades\DB;

class OrderItemRepository extends BaseRepository implements OrderItemRepositoryInterface
{
    public function __construct(OrderItem $model)
    {
        parent::__construct($model);
    }

    public function createOrderItem($order_id, $product_id, $product_color_id, $count, $price, $discount, $final_price ,$guarantyId ,$guarantyPrice, $snappayFee = 0, $torobpayFee = 0)
    {
        $this->create([
            "order_id" => $order_id,
            "product_id" => $product_id,
            "product_color_id" => $product_color_id,
            "count" => $count,
            "price" => $price,
            "discount" => $discount,
            "guaranty_id" => $guarantyId,
            "guaranty_price" => $guarantyPrice,
            "snappay_fee" => $snappayFee,
            "torobpay_fee" => $torobpayFee,
            "final_price" => $final_price
        ]);
    }

    public function getByOrderId($orderId)
    {
        return $this->model::where("order_id", $orderId)->get();
    }

    public function sumFinalPrice($orderId)
    {
        return (int)$this->model::where("order_id", $orderId)->sum(DB::raw("final_price * count"));
    }
}
