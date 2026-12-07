<?php

namespace App\Http\Resources\OrderInfo;

use App\Http\Resources\City\CityResource;
use App\Http\Resources\Province\ProvinceResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\TehranDate;

/** @mixin \App\Models\OrderInfo */
class OrderInfoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mobile' => $this->mobile,
            'tell' => $this->tell,
            'province_id' => $this->province_id,
            'city_id' => $this->city_id,
            'address' => $this->address,
            'last_name' => $this->last_name,
            'national_code' => $this->national_code,
            'zip_code' => $this->zip_code,
            'created_at' => TehranDate::format($this->created_at),
            'updated_at' => TehranDate::format($this->updated_at),

            'city'=>new CityResource($this->whenLoaded("city")),
            'province'=>new ProvinceResource($this->whenLoaded("province")),
        ];
    }
}
