<?php

namespace App\Services\CartItem;

interface CartItemServiceInterface
{
    public function calculatePrice($cartItems, $isDigipay = false, $isSnappay = false, $isTorobpay = false): array;

    public function checkAllow($cartItems): bool;

    public function checkLimit($cartItems): bool;

    public function checkoutCart($userId): bool;

    public function convertCartItemToOrderItem($cartItems, $orderId, $disableDiscount = false, $isSnappay = false, $isTorobpay = false): bool;
}
