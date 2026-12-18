<?php

namespace App\Http\Resources\Product;

use App\Http\Resources\Brand\BrandResource;
use App\Http\Resources\Guaranty\GuarantyResource;
use App\Http\Resources\ProductVideo\ProductVideoResource;
use App\Http\Resources\Vlog\VlogResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Morilog\Jalali\Jalalian;
use App\Http\Resources\Comment\CommentResource;
use App\Http\Resources\ProductImage\ProductImageResource;
use App\Http\Resources\ProductOption\ProductOptionResource;
use App\Http\Resources\GroupProduct\GroupProductResource;
use App\Http\Resources\ProductColor\ProductColorResource;

/** @mixin \App\Models\Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = Auth::guard('sanctum')->user();
        $isFavorite = false;
        if ($user)
            $isFavorite = $user->favorites()->where('product_id', $this->id)->exists();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'status' => $this->status,
            'view' => $this->view,
            'images_count' => $this->images_count,
            'description' => $this->description,
            'category' => $this->categories->first()->name ?? "",
            'category_ids' => $this->productCategories->pluck('category_id'),
            'category_id' => $this->categories->first()->id ?? "",
            'brand_id' => $this->brand_id,
            'brand_name' => $this->brand?->name,
            'guaranty_ids' => $this->productGuaranties->pluck('guaranty_id'),
            'guaranty_id' => $this->guaranty_id,
            'min_price' => $this->getMinColorPrice(),
            'rating' => $this->getRatingAvg(),
            'favorite' => $isFavorite,
            'study' => $this->study,
            'is_stock' => $this->is_stock,
            'type' => $this->type,
            'unboxing_video' => $this->unboxing_video,
            'intro_video' => $this->intro_video,
            'usage_video' => $this->usage_video,
            'meta_description' => $this->meta_description,
            'meta_title' => $this->meta_title,
            'unboxing' => new VlogResource($this->unboxing),
            'intro' => new VlogResource($this->intro),
            'usage' => new VlogResource($this->usage),
            'review' => $this->review,
            'stock_of' => $this->stock_of,
            'testing_time' => $this->testing_time,
            'guaranty_time' => $this->guaranty_time,
            'stockOf' => new ProductResource($this->whenLoaded("stockOf")),
            'guaranty' => new GuarantyResource($this->guaranty),
            'guaranties' => GuarantyResource::collection($this->guaranties),
            'productOptions' => ProductOptionResource::collection($this->productOptions),
            'colors' => ProductColorResource::collection($this->activeProductColors),
            'comments' => CommentResource::collection($this->confirmedComments),
            'images' => ProductImageResource::collection($this->images),
            'brand' => new BrandResource($this->brand),
            'videos' => ProductVideoResource::collection($this->videos),
            'groupItems' => GroupProductResource::collection($this->groupItems),
            'length' => $this->length,
            'width' => $this->width,
            'height' => $this->height,
            'weight' => $this->weight,
            'use_packet' => $this->use_packet,
            'allow_digipay' => $this->allow_digipay,
            'allow_snappay' => $this->allow_snappay,
            'allow_torobpay' => $this->allow_torobpay,
            'digipay_extra_price' => $this->digipay_extra_price,
            'snappay_extra_price' => $this->snappay_extra_price,
            'torobpay_extra_price' => $this->torobpay_extra_price,
            'created_at' => Jalalian::fromDateTime($this->created_at)->format('Y/m/d H:i:s'),
            'updated_at' => Jalalian::fromDateTime($this->updated_at)->format('Y/m/d H:i:s'),
        ];
    }
}
