<?php

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\GoodsReceipt;
use App\Models\Material;
use App\Models\PurchaseOrder;
use App\Models\StorageLocation;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GoodsReceiptService;
use App\Services\PurchaseOrderService;
use App\Services\PurchaseRequisitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Memastikan halaman stok di panel Filament benar-benar tampil (termasuk kueri saldo berjalan
 * pada Kartu Stok) dan tombol yang benar muncul untuk peran yang benar.
 */

// Hapus baris ini bila Pest.php sudah menerapkan RefreshDatabase untuk folder Feature
uses(RefreshDatabase::class);

function spUser(UserRole $role, ?int $departmentId = null): User
{
    return User::factory()->create(['role' => $role, 'department_id' => $departmentId]);
}

beforeEach(function () {
    $dept = Department::create(['code' => 'PRD', 'name' => 'Produksi']);
    $this->staff = spUser(UserRole::Staff, $dept->id);
    $this->manager = spUser(UserRole::Manager, $dept->id);
    $this->purchasing = spUser(UserRole::Purchasing);
    $this->warehouse = spUser(UserRole::Warehouse);

    $this->vendor = Vendor::create(['code' => 'VND-001', 'name' => 'Vendor Uji', 'is_active' => true]);
    $this->location = StorageLocation::create(['code' => 'GD-01', 'name' => 'Gudang Utama']);
    // Stok minimum 100 sehingga penerimaan 10 PCS menghasilkan status "di bawah minimum"
    $this->pcs = Material::create(['code' => 'MAT-001', 'name' => 'Baut Uji', 'base_uom' => 'PCS', 'qty_decimals' => 0, 'min_stock' => 100]);

    $this->issuedPo = function (): PurchaseOrder {
        $prService = app(PurchaseRequisitionService::class);
        $pr = $prService->create($this->staff, [], [['material_id' => $this->pcs->id, 'quantity' => '10']]);
        $pr = $prService->approve($prService->submit($pr, $this->staff), $this->manager);

        $poService = app(PurchaseOrderService::class);
        $po = $poService->createFromRequisition($pr, $this->purchasing, $this->vendor->id, [$this->pcs->id => '2500']);
        $poService->issue($po, $this->purchasing);

        return PurchaseOrder::with('items')->findOrFail($po->id);
    };

    $this->receivedGr = function (PurchaseOrder $po): GoodsReceipt {
        return app(GoodsReceiptService::class)->receive($po, $this->warehouse, $this->location->id, [
            ['purchase_order_item_id' => $po->items->first()->id, 'quantity' => '10'],
        ]);
    };
});

it('gudang melihat tombol Terima Barang pada PO yang terbit, purchasing tidak', function () {
    $po = ($this->issuedPo)();

    $this->actingAs($this->warehouse)->get("/admin/purchase-orders/{$po->id}")
        ->assertOk()
        ->assertSee('Terima Barang');

    $this->actingAs($this->purchasing)->get("/admin/purchase-orders/{$po->id}")
        ->assertOk()
        ->assertDontSee('Terima Barang');
});

it('gudang membuka daftar dan halaman Goods Receipt', function () {
    $gr = ($this->receivedGr)(($this->issuedPo)());

    $this->actingAs($this->warehouse)->get('/admin/goods-receipts')
        ->assertOk()
        ->assertSee($gr->number);

    $this->actingAs($this->warehouse)->get("/admin/goods-receipts/{$gr->id}")
        ->assertOk()
        ->assertSee($gr->number)
        ->assertSee($gr->purchaseOrder->number);
});

it('gudang membuka Saldo Stok dan melihat penanda di bawah minimum', function () {
    ($this->receivedGr)(($this->issuedPo)());

    $this->actingAs($this->warehouse)->get('/admin/stock-balances')
        ->assertOk()
        ->assertSee('Baut Uji')
        ->assertSee('Di bawah minimum');
});

it('gudang membuka Kartu Stok dengan saldo berjalan', function () {
    $gr = ($this->receivedGr)(($this->issuedPo)());

    $this->actingAs($this->warehouse)->get('/admin/stock-movements')
        ->assertOk()
        ->assertSee($gr->number)
        ->assertSee('Penerimaan Barang');
});

it('staff tidak boleh membuka halaman stok', function () {
    $gr = ($this->receivedGr)(($this->issuedPo)());

    foreach (['/admin/goods-receipts', "/admin/goods-receipts/{$gr->id}", '/admin/stock-balances', '/admin/stock-movements'] as $url) {
        $this->actingAs($this->staff)->get($url)->assertForbidden();
    }
});

it('manager dan purchasing dapat melihat Kartu Stok', function () {
    ($this->receivedGr)(($this->issuedPo)());

    $this->actingAs($this->manager)->get('/admin/stock-movements')->assertOk();
    $this->actingAs($this->purchasing)->get('/admin/stock-balances')->assertOk();
});
