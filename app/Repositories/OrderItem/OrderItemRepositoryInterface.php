<?php

namespace App\Repositories\OrderItem;

use App\Repositories\Base\BaseRepositoryInterface;

interface OrderItemRepositoryInterface extends  BaseRepositoryInterface
{
    public function createOrderItem($order_id,$product_id,$product_color_id,$count,$price,$discount,$final_price ,$guarantyId,$guarantyPrice, $snappayFee = 0, $torobpayFee = 0);

    public function getByOrderId($orderId);

    public function sumFinalPrice($orderId);
}
