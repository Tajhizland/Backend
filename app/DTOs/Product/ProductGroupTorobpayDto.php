<?php

namespace App\DTOs\Product;

class ProductGroupTorobpayDto
{
    public function __construct(
        public mixed $torobpay,
        public array $ids = [],
    )
    {
    }
}
