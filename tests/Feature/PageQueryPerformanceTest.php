<?php

use App\Models\Branch;
use App\Models\LocationPrice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\LocationPriceService;
use App\Support\InitialsAvatar;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->branch = Branch::where('code', 'MAIN')->firstOrFail();
    $this->inventory = app(InventoryService::class);
    $this->location = $this->inventory->getDispensingLocation($this->branch->id);
    $this->actingAs($this->admin);

    $this->move = fn (Product $product, string $type, float $quantity, array $extra = []) => StockMovement::create([
        'branch_id' => $this->branch->id, 'product_id' => $product->id, 'stock_location_id' => $this->location->id,
        'movement_type' => $type, 'quantity' => $quantity, 'created_by' => $this->admin->id, 'movement_date' => today(), ...$extra,
    ]);
});

test('batched stock balances and average costs match the single product calculations', function () {
    $products = Product::query()->take(3)->get();
    ($this->move)($products[0], 'direct_stock_in', 10, ['quantity_in' => 10, 'quantity_out' => 0, 'unit_cost' => 100]);
    ($this->move)($products[0], 'direct_stock_in', 5, ['unit_cost' => 130.55]);
    ($this->move)($products[0], 'sale_out', 2.5);
    ($this->move)($products[1], 'direct_stock_in', 4);

    $balances = $this->inventory->getStockBalances([$this->location->id], $this->branch->id);
    $costs = $this->inventory->getAverageCosts($products->modelKeys(), $this->location->id, $this->branch->id);

    foreach ($products as $product) {
        $expected = StockMovement::where('product_id', $product->id)->where('stock_location_id', $this->location->id)
            ->where('branch_id', $this->branch->id)->get()->sum(fn (StockMovement $movement) => $movement->signedQuantity());

        expect($balances[$product->id][$this->location->id] ?? 0.0)->toEqualWithDelta($expected, 0.0001)
            ->and($costs[$product->id] ?? 0.0)->toEqualWithDelta($this->inventory->getAverageCost($product->id, $this->location->id, $this->branch->id), 0.000001);
    }
    expect($this->inventory->getStockBalances([]))->toBe([]);
});

test('batched base prices match priceFor including location overrides', function () {
    $products = Product::query()->take(3)->get();
    LocationPrice::create([
        'company_id' => $products[0]->company_id, 'product_id' => $products[0]->id, 'stock_location_id' => $this->location->id,
        'unit_key' => 0, 'retail_price' => 4321, 'wholesale_price' => null, 'is_active' => true,
    ]);
    $prices = app(LocationPriceService::class);

    foreach (['retail', 'wholesale'] as $mode) {
        $batch = $prices->basePricesFor($products, $this->location, $mode);
        foreach ($products as $product) {
            expect($batch[$product->id])->toBe($prices->priceFor($product, $this->location, $mode));
        }
    }
    expect($prices->basePricesFor($products, $this->location, 'retail')[$products[0]->id])->toBe(4321.0);
});

test('page queries do not grow with the number of products', function (string $route) {
    $count = function () use ($route): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route($route))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count();
    $before = $count();

    $template = Product::query()->firstOrFail();
    foreach (range(1, 12) as $i) {
        $copy = $template->replicate();
        $copy->forceFill(['name' => "AAA Copy {$i}", 'sku' => "COPY-{$i}", 'barcode' => null, 'status' => 'active'])->save();
        ($this->move)($copy, 'direct_stock_in', 3, ['unit_cost' => 50]);
    }

    expect($count())->toBeLessThanOrEqual($before + 6);
})->with(['dashboard', 'pos.index', 'reports.stock-valuation']);

test('staff pages load no fonts or avatars from external servers', function () {
    $this->get(route('dashboard'))->assertOk()
        ->assertDontSee('fonts.bunny.net', false)
        ->assertDontSee('ui-avatars.com', false)
        ->assertSee(InitialsAvatar::dataUri($this->admin->name), false);

    expect(base64_decode(str(InitialsAvatar::dataUri('<b> & x'))->after('base64,')->toString()))->not->toContain('<b');
});

test('pos search does not resend the customer list until it changes', function () {
    $customer = ['branch_id' => $this->branch->id, 'customer_type' => 'credit', 'credit_limit' => 0, 'opening_balance' => 0, 'balance_amount' => 0, 'status' => 'active'];
    \App\Models\Customer::create([...$customer, 'name' => 'Listed Once Customer', 'phone' => '0700000901']);

    $pos = \Livewire\Volt\Volt::test('pos.index')->assertSee('Listed Once Customer');
    $version = $pos->get('customer_options_version');

    $pos->set('search', 'cement')
        ->assertDontSee('Listed Once Customer')
        ->assertSet('customer_options_version', $version);

    $pos->set('quick_customer_name', 'Quick Added Customer')
        ->set('quick_customer_phone', '0700000902')
        ->call('saveQuickCustomer')
        ->assertHasNoErrors()
        ->assertSee('Listed Once Customer')
        ->assertSee('Quick Added Customer');

    expect($pos->get('customer_options_version'))->not->toBe($version);
});
