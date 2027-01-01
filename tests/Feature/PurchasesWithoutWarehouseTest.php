<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\WhatsAppPurchaseNotificationService;
use Database\Seeders\DatabaseSeeder;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->branch = Branch::where('code', 'MAIN')->firstOrFail();
    $this->dispensing = app(InventoryService::class)->getDispensingLocation($this->branch->id);
    $this->actingAs($this->admin);

    // Mirrors a live company: no warehouse, but inventory_mode left on multi_location.
    $this->setting = Setting::query()->firstOrFail();
    $this->setting->update([
        'enable_warehouse' => false,
        'allow_direct_stock_in' => true,
        'allow_purchases_without_warehouse' => true,
        'inventory_mode' => 'multi_location',
        'default_stock_location_id' => $this->dispensing->id,
    ]);
});

test('purchases and direct stock in are both available when purchases are allowed without a warehouse', function () {
    foreach (['purchases.index', 'purchases.create', 'suppliers.index', 'supplier-balances.index', 'direct-stock-in.index'] as $route) {
        $this->get(route($route))->assertOk();
    }

    $this->get(route('dashboard'))->assertOk()
        ->assertSee(route('purchases.index'), false)
        ->assertSee(route('direct-stock-in.index'), false);
    $this->get(route('stock-transfers.index'))->assertForbidden();
});

test('purchases stay hidden without a warehouse by default', function () {
    $this->setting->update(['allow_purchases_without_warehouse' => false]);

    $this->get(route('purchases.index'))->assertForbidden();
    $this->get(route('suppliers.index'))->assertForbidden();
    $this->get(route('dashboard'))->assertOk()->assertDontSee('href="'.route('purchases.index').'"', false);
    $this->get(route('direct-stock-in.index'))->assertOk();
});

test('a purchase without a warehouse is received straight into the dispensing area', function () {
    $store = app(InventoryService::class)->getMainStoreLocation($this->branch->id);
    $product = Product::query()->where('status', 'active')->firstOrFail();
    $product->update(['tracks_batch' => false, 'tracks_expiry' => false]);
    $supplier = Supplier::query()->first() ?: Supplier::create(['name' => 'Test Supplier', 'phone' => '0700000001', 'status' => 'active']);
    $purchase = Purchase::create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'reference_number' => 'PO-NOWH-1',
        'purchase_date' => today(), 'status' => 'ordered', 'subtotal' => 500, 'total_amount' => 500,
        'created_by' => $this->admin->id,
    ]);
    $item = $purchase->items()->create([
        'branch_id' => $this->branch->id, 'product_id' => $product->id, 'ordered_quantity' => 5,
        'received_quantity' => 0, 'cost_price' => 100, 'selling_price' => 150, 'line_total' => 500,
    ]);
    $before = app(InventoryService::class)->getProductStock($product->id, $this->dispensing->id, $this->branch->id);

    Volt::test('purchases.receive', ['purchase' => $purchase])
        ->assertSet('default_stock_location_id', (string) $this->dispensing->id)
        ->set("lines.{$item->id}.quantity", '5')
        ->set("lines.{$item->id}.stock_location_id", (string) $store->id)
        ->call('postReceipt')
        ->assertHasErrors(["lines.{$item->id}.stock_location_id"])
        ->set("lines.{$item->id}.stock_location_id", (string) $this->dispensing->id)
        ->call('postReceipt')
        ->assertHasNoErrors();

    expect(app(InventoryService::class)->getProductStock($product->id, $this->dispensing->id, $this->branch->id))->toBe($before + 5.0)
        ->and(StockMovement::where('stock_location_id', $store->id)->where('movement_type', 'purchase_receipt')->exists())->toBeFalse()
        ->and($purchase->fresh()->status)->toBe('received');
});

test('an admin can turn on purchases without switching the locked warehouse mode on', function () {
    $this->setting->update(['allow_purchases_without_warehouse' => false]);
    StockMovement::create([
        'branch_id' => $this->branch->id, 'product_id' => Product::query()->value('id'), 'stock_location_id' => $this->dispensing->id,
        'movement_type' => 'direct_stock_in', 'quantity' => 1, 'quantity_in' => 1, 'quantity_out' => 0,
        'created_by' => $this->admin->id, 'movement_date' => today(),
    ]);

    Volt::test('settings.inventory')
        ->set('allow_purchases_without_warehouse', true)
        ->call('save')
        ->assertHasNoErrors();

    $setting = $this->setting->fresh();
    expect($setting->allow_purchases_without_warehouse)->toBeTrue()
        ->and($setting->enable_warehouse)->toBeFalse()
        ->and($setting->allow_direct_stock_in)->toBeTrue()
        ->and($setting->inventory_mode)->toBe('multi_location')
        ->and((int) $setting->default_stock_location_id)->toBe($this->dispensing->id)
        ->and(StockLocation::whereKey($this->dispensing->id)->value('status'))->toBe('active');
});

test('a failing order notification does not break saving the purchase', function () {
    $this->mock(WhatsAppPurchaseNotificationService::class)
        ->shouldReceive('queuePurchase')->once()->andThrow(new RuntimeException('PDF failed'));
    $supplier = Supplier::create(['name' => 'Test Supplier', 'phone' => '0700000002', 'status' => 'active']);

    $purchase = Purchase::create([
        'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id, 'reference_number' => 'PO-NOTIFY-1',
        'purchase_date' => today(), 'status' => 'draft', 'total_amount' => 0, 'created_by' => $this->admin->id,
    ]);

    expect($purchase->fresh())->not->toBeNull();
});
