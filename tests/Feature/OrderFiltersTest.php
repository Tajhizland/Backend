<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Repositories\Order\OrderRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderFiltersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'settings.paginated_size' => 100]);
        DB::purge('sqlite');
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->integer('status');
            $table->integer('delivery_method');
            $table->integer('payment_method');
        });
        DB::table('orders')->insert([
            ['id' => 1, 'status' => 0, 'delivery_method' => 1, 'payment_method' => 1],
            ['id' => 2, 'status' => 6, 'delivery_method' => 2, 'payment_method' => 4],
            ['id' => 3, 'status' => 7, 'delivery_method' => 3, 'payment_method' => 5],
            ['id' => 4, 'status' => 6, 'delivery_method' => 3, 'payment_method' => 4],
            // Exact matching must not confuse 1 with 10.
            ['id' => 5, 'status' => 6, 'delivery_method' => 10, 'payment_method' => 10],
        ]);
    }

    private function ids(array $filters): array
    {
        $this->app->instance('request', Request::create('/api/v1/admin/order/dataTable', 'GET', ['filter' => $filters]));
        return (new OrderRepository(new Order()))->dataTable()->getCollection()->pluck('id')->all();
    }

    public function test_multiple_choices_match_any_value_within_each_filter_and_all_filters_together(): void
    {
        $this->assertSame([2, 1], $this->ids([
            'status' => '0,6', 'delivery_method' => '1,2', 'payment_method' => '1,4',
        ]));
    }

    public function test_single_values_and_array_choices_are_supported(): void
    {
        $this->assertSame([1], $this->ids(['payment_method' => '1']));
        $this->assertSame([4, 3, 2], $this->ids([
            'status' => ['6', '7'], 'delivery_method' => ['2', '3'], 'payment_method' => ['4', '5'],
        ]));
    }

    public function test_clearing_filters_returns_all_orders(): void
    {
        $this->assertSame([5, 4, 3, 2, 1], $this->ids([]));
    }
}
