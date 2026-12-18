<?php

namespace App\Repositories\Order;

use App\Models\Order;
use App\Repositories\Base\BaseRepository;
use App\Services\Sort\Order\SortOrderByUserMobile;
use App\Services\Sort\Order\SortOrderByUserName;
use Carbon\Carbon;
use Morilog\Jalali\Jalalian;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class OrderRepository extends BaseRepository implements OrderRepositoryInterface
{
    public function __construct(Order $model)
    {
        parent::__construct($model);
    }

    public function userOrderPaginate($userId)
    {
        return $this->model::with(["orderItems.product", "orderItems.productColor", "orderItems.guaranty"])->where("user_id", $userId)->paid()->latest("id")->paginate($this->pageSize);
    }

    public function setStatus(Order $order, $status)
    {
        return $order->update(["status" => $status]);
    }

    public function onHoldDataTable()
    {
        return $this->model::hasOnHoldPending()->latest("id")->paginate($this->pageSize);
    }

    public function dataTable()
    {
        return QueryBuilder::for(Order::class)
            ->allowedFilters(...['id', 'user_id', 'price', 'delivery_price', 'final_price', 'total_price', 'use_wallet_price',
                AllowedFilter::exact('status'), AllowedFilter::exact('payment_method'), AllowedFilter::exact('delivery_method'),
                'order_date', 'delivery_date', 'tracking_number', 'created_at',
                AllowedFilter::callback('user', function ($query, $value) {
                    $query->whereHas('user', function ($query) use ($value) {
                        $query->where('name', 'like', '%' . $value . '%');
                    });
                }),
                AllowedFilter::callback('mobile', function ($query, $value) {
                    $query->whereHas('user', function ($query) use ($value) {
                        $query->where('username', 'like', '%' . $value . '%');
                    });
                })
            ])
            ->allowedSorts(...['id', 'user_id', 'price', 'delivery_price', 'final_price', 'use_wallet_price', 'total_price',
                'status', 'payment_method', 'delivery_method', 'order_date', 'delivery_date', 'created_at'
                , AllowedSort::custom("user", new SortOrderByUserName())
                , AllowedSort::custom("mobile", new SortOrderByUserMobile())
            ])
            ->latest("id")
            ->paginate($this->pageSize);
    }

    public function updateOrderStatus(Order $order, $status)
    {
        return $order->update(["status" => $status]);
    }

    public function findWithDetails($id)
    {
        return $this->model::with(["delivery", "payment", "orderInfo", "orderInfo.city", "orderInfo.province", "orderItems.product", "orderItems.productColor", "orderItems.guaranty"])
            ->where("id", $id)
            ->first();
    }

    public function totalPriceChartData($fromDate, $toDate)
    {
        if ($fromDate) {
            $startDate = Carbon::parse($fromDate);
        } else {
            $startDate = Carbon::now()->subDays(30);
        }

        if ($toDate) {
            $endDate = Carbon::parse($toDate);
        } else {
            $endDate = Carbon::now();
        }
        // گرفتن سفارش‌های پرداخت‌شده و جمع زدن بر اساس روز شمسی
        $data = $this->model::whereBetween('order_date', [$startDate, $endDate])
            ->paid()
            ->get()
            ->groupBy(function ($order) {
                return \App\Support\TehranDate::format($order->order_date, 'Y/m/d');
            })
            ->mapWithKeys(function ($orders, $date) {
                return [$date => $orders->sum('total_price')];
            });

        // ساخت لیست همه روزها از ۳۰ روز پیش تا امروز (شمسی)
        $dates = collect();
        for ($date = $startDate->copy(); $date <= $endDate; $date->addDay()) {
            $dates->push(Jalalian::fromDateTime($date)->format('Y/m/d'));
        }

        // ساخت خروجی نهایی با مقدار 0 برای روزهای بدون سفارش
        $final = $dates->map(function ($date) use ($data) {
            return [
                'date' => $date,
                'value' => $data[$date] ?? 0,
            ];
        });

        return $final->values();

    }

    public function totalCountChartData($fromDate, $toDate)
    {
        if ($fromDate) {
            $startDate = Carbon::parse($fromDate);
        } else {
            $startDate = Carbon::now()->subDays(30);
        }

        if ($toDate) {
            $endDate = Carbon::parse($toDate);
        } else {
            $endDate = Carbon::now();
        }
        // مرحله 1: خروجی اصلی
        $data = $this->model::where('order_date', '>=', $startDate)
            ->paid()
            ->get()
            ->groupBy(function ($order) {
                return \App\Support\TehranDate::format($order->order_date, 'Y/m/d');
            })
            ->mapWithKeys(function ($orders, $date) {
                return [$date => $orders->count()];
            });

        // مرحله 2: لیست تاریخ‌ها از ۳۰ روز پیش تا امروز
        $dates = collect();
        for ($date = $startDate->copy(); $date <= $endDate; $date->addDay()) {
            $dates->push(Jalalian::fromDateTime($date)->format('Y/m/d'));
        }

        // مرحله 3: ترکیب داده‌ها با مقدار صفر برای روزهای بدون سفارش
        $final = $dates->map(function ($date) use ($data) {
            return [
                'date' => $date,
                'value' => $data[$date] ?? 0,
            ];
        });

        return $final->values();
    }

    public function todayOrderCount()
    {
        return $this->model::whereDate('order_date', Carbon::today())->paid()->count();
    }

    public function digipaySumOrder($startDate, $endDate)
    {
        return $this->gatewaySumOrder(\App\Enums\PaymentGateway::DigiPay->value, $startDate, $endDate);
    }

    public function gatewaySumOrder(int $gateway, string $startDate, string $endDate)
    {
        return $this->model::where('payment_method', $gateway)
            ->whereBetween('order_date', [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()])
            ->paid()->sum('total_price');
    }
}
