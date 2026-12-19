<?php

use App\Filament\Admin\Pages\EditStockIn;
use App\Models\Location;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockEntry;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('adjusts the quantity of an existing item without error', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $location = Location::factory()->create();
    $vendor = Vendor::factory()->create();
    $product = Product::factory()->create(['purchase_price' => 60000]);

    $entry = StockEntry::create([
        'type' => 'in',
        'location_id' => $location->id,
        'vendor_id' => $vendor->id,
        'created_by' => $admin->id,
    ]);

    $entry->items()->create([
        'product_id' => $product->id,
        'qty' => 5,
        'unit_price' => 50000,
    ]);

    $component = Livewire::test(EditStockIn::class, ['record' => $entry]);

    $component
        ->call('incrementItem', $product->id)
        ->assertSet('items.0.qty', 6);

    $component
        ->call('decrementItem', $product->id)
        ->assertSet('items.0.qty', 5);

    $component
        ->call('updateItemQty', $product->id, 8)
        ->assertSet('items.0.qty', 8)
        ->assertSet('items.0.price', 50000.0);
});

it('does not inflate stock when editing a stock-in after stock has moved out', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $location = Location::factory()->create();
    $vendor = Vendor::factory()->create();
    $product = Product::factory()->create(['purchase_price' => 60000]);

    $entry = StockEntry::create([
        'type' => 'in',
        'location_id' => $location->id,
        'vendor_id' => $vendor->id,
        'created_by' => $admin->id,
    ]);

    $entry->items()->create([
        'product_id' => $product->id,
        'qty' => 10,
        'unit_price' => 50000,
    ]);

    $stock = Stock::factory()->create([
        'product_id' => $product->id,
        'location_id' => $location->id,
        'qty' => 6, // 10 received, then 4 transferred/sold out
        'purchase_price' => 50000,
    ]);

    Livewire::test(EditStockIn::class, ['record' => $entry])
        ->fillForm([
            'vendor_id' => $vendor->id,
            'location_id' => $location->id,
            'notes' => null,
        ])
        ->call('save');

    $stock->refresh();

    expect($stock->qty)->toBe(6);
});

it('keeps a stock-in history entry for every product after editing', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $location = Location::factory()->create();
    $vendor = Vendor::factory()->create();
    $productA = Product::factory()->create();
    $productB = Product::factory()->create();

    $entry = StockEntry::create([
        'type' => 'in',
        'location_id' => $location->id,
        'vendor_id' => $vendor->id,
        'created_by' => $admin->id,
    ]);

    $entry->items()->create(['product_id' => $productA->id, 'qty' => 5, 'unit_price' => 50000]);
    $entry->items()->create(['product_id' => $productB->id, 'qty' => 3, 'unit_price' => 70000]);

    foreach ($entry->items as $item) {
        StockMovement::create([
            'product_id' => $item->product_id,
            'location_id' => $location->id,
            'type' => 'in',
            'quantity' => $item->qty,
            'related_type' => StockEntry::class,
            'related_id' => $entry->id,
            'created_by' => $admin->id,
        ]);
    }

    Livewire::test(EditStockIn::class, ['record' => $entry])
        ->fillForm([
            'vendor_id' => $vendor->id,
            'location_id' => $location->id,
            'notes' => null,
        ])
        ->call('save');

    $movements = StockMovement::where('related_type', StockEntry::class)
        ->where('related_id', $entry->id)
        ->where('type', 'in')
        ->get();

    expect($movements)->toHaveCount(2)
        ->and($movements->pluck('product_id')->sort()->values()->all())
        ->toEqual(collect([$productA->id, $productB->id])->sort()->values()->all());
});
