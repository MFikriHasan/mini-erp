<?php

use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\Department;
use App\Models\GoodsReceipt;
use App\Models\Material;
use App\Models\PurchaseOrder;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GoodsReceiptService;
use App\Services\PurchaseOrderService;
use App\Services\PurchaseRequisitionService;
use App\Services\StockService;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

// Hapus baris ini bila Pest.php sudah menerapkan RefreshDatabase untuk folder Feature
uses(RefreshDatabase::class);

function grUser(UserRole $role, ?int $departmentId = null): User
{
    return User::factory()->create(['role' => $role, 'department_id' => $departmentId]);
}

function grValidationErrors(Closure $action): array
{
    try {
        $action();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    throw new RuntimeException('Diharapkan ValidationException, tetapi tidak dilempar.');
}

beforeEach(function () {
    $this->prService = app(PurchaseRequisitionService::class);
    $this->poService = app(PurchaseOrderService::class);
    $this->grService = app(GoodsReceiptService::class);
    $this->stock = app(StockService::class);

    $dept = Department::create(['code' => 'PRD', 'name' => 'Produksi']);
    $this->staff = grUser(UserRole::Staff, $dept->id);
    $this->manager = grUser(UserRole::Manager, $dept->id);
    $this->purchasing = grUser(UserRole::Purchasing);
    $this->warehouse = grUser(UserRole::Warehouse);

    $this->vendor = Vendor::create(['code' => 'VND-001', 'name' => 'Vendor Uji', 'is_active' => true]);
    $this->location = StorageLocation::create(['code' => 'GD-01', 'name' => 'Gudang Utama']);
    $this->pcs = Material::create(['code' => 'MAT-001', 'name' => 'Baut', 'base_uom' => 'PCS', 'qty_decimals' => 0, 'min_stock' => 0]);
    $this->kg = Material::create(['code' => 'MAT-008', 'name' => 'Plat Baja', 'base_uom' => 'KG', 'qty_decimals' => 3, 'min_stock' => 0]);

    // PO berisi 10 PCS dan 12.5 KG yang sudah melewati alur PR sampai diterbitkan
    $this->approvedPr = function () {
        $pr = $this->prService->create($this->staff, [], [
            ['material_id' => $this->pcs->id, 'quantity' => '10'],
            ['material_id' => $this->kg->id, 'quantity' => '12.5'],
        ]);

        return $this->prService->approve($this->prService->submit($pr, $this->staff), $this->manager);
    };

    $this->draftPo = function (): PurchaseOrder {
        $po = $this->poService->createFromRequisition(($this->approvedPr)(), $this->purchasing, $this->vendor->id, [
            $this->pcs->id => '2500', $this->kg->id => '15000.5',
        ]);

        return PurchaseOrder::with('items')->findOrFail($po->id);
    };

    $this->issuedPo = function (): PurchaseOrder {
        $po = ($this->draftPo)();
        $this->poService->issue($po, $this->purchasing);

        return PurchaseOrder::with('items')->findOrFail($po->id);
    };

    // Baris penerimaan: [material_id => kuantitas]; material yang tidak disebut dianggap tidak diterima
    $this->lines = fn (PurchaseOrder $po, array $quantities): array => $po->items->map(fn ($item) => [
        'purchase_order_item_id' => $item->id,
        'quantity' => $quantities[$item->material_id] ?? '0',
    ])->values()->all();

    $this->receive = fn (PurchaseOrder $po, array $quantities) => $this->grService->receive(
        $po, $this->warehouse, $this->location->id, ($this->lines)($po, $quantities),
    );
});

// ---------------- Penerimaan penuh ----------------
it('gudang menerima seluruh PO: GR, ledger, saldo, dan status PO terbentuk', function () {
    $po = ($this->issuedPo)();

    $receipt = ($this->receive)($po, [$this->pcs->id => '10', $this->kg->id => '12.5']);

    expect($receipt->number)->toBe('GR-'.now()->year.'-0001')
        ->and($receipt->received_by)->toBe($this->warehouse->id)
        ->and($receipt->items)->toHaveCount(2)
        ->and($this->stock->balance($this->pcs, $this->location))->toBe('10.000')
        ->and($this->stock->balance($this->kg, $this->location))->toBe('12.500')
        ->and(StockMovement::count())->toBe(2)
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::Completed)
        ->and($this->stock->inconsistencies())->toBe([]);

    // Setiap baris ledger menunjuk ke item GR sumbernya
    $kgItem = $receipt->items->firstWhere('material_id', $this->kg->id);
    $movement = $kgItem->stockMovements()->first();

    expect($movement->quantity)->toBe('12.500')
        ->and($movement->reference->is($kgItem))->toBeTrue();

    foreach ($po->fresh()->items as $item) {
        expect(Quantity::compare($item->received_quantity, $item->quantity))->toBe(0);
    }
});

// ---------------- Penerimaan parsial ----------------
it('penerimaan parsial membuat PO diterima sebagian, lalu penerimaan berikutnya menyelesaikannya', function () {
    $po = ($this->issuedPo)();

    ($this->receive)($po, [$this->pcs->id => '4', $this->kg->id => '4.125']);

    $partial = $po->fresh()->load('items');
    $kgItem = $partial->items->firstWhere('material_id', $this->kg->id);

    expect($partial->status)->toBe(PurchaseOrderStatus::PartiallyReceived)
        ->and($kgItem->received_quantity)->toBe('4.125')
        ->and($kgItem->remaining_quantity)->toBe('8.375')
        ->and($this->stock->balance($this->kg, $this->location))->toBe('4.125');

    $second = ($this->receive)($po->fresh()->load('items'), [$this->pcs->id => '6', $this->kg->id => '8.375']);

    expect($second->number)->toBe('GR-'.now()->year.'-0002')
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::Completed)
        ->and($this->stock->balance($this->pcs, $this->location))->toBe('10.000')
        ->and($this->stock->balance($this->kg, $this->location))->toBe('12.500')
        ->and($this->stock->inconsistencies())->toBe([]);
});

it('baris dengan kuantitas kosong atau nol dilewati', function () {
    $po = ($this->issuedPo)();

    $receipt = ($this->receive)($po, [$this->pcs->id => '10']);   // kg tidak disebut (nol)

    expect($receipt->items)->toHaveCount(1)
        ->and($this->stock->balance($this->kg, $this->location))->toBe('0.000')
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::PartiallyReceived);
});

// ---------------- Penolakan ----------------
it('menolak penerimaan melebihi sisa PO tanpa mengubah apa pun', function () {
    $po = ($this->issuedPo)();
    ($this->receive)($po, [$this->kg->id => '4.125']);                      // sisa menjadi 8.375

    $po = $po->fresh()->load('items');
    $errors = grValidationErrors(fn () => ($this->receive)($po, [$this->kg->id => '8.376']));

    expect($errors)->toHaveKey('lines.1.quantity')
        ->and(GoodsReceipt::count())->toBe(1)
        ->and(StockMovement::count())->toBe(1)
        ->and($this->stock->balance($this->kg, $this->location))->toBe('4.125')
        ->and($po->fresh()->items->firstWhere('material_id', $this->kg->id)->received_quantity)->toBe('4.125');
});

it('menerima tepat sebesar sisa PO diperbolehkan', function () {
    $po = ($this->issuedPo)();
    ($this->receive)($po, [$this->kg->id => '4.125']);

    $receipt = ($this->receive)($po->fresh()->load('items'), [$this->kg->id => '8.375']);

    expect($receipt->items)->toHaveCount(1)
        ->and($this->stock->balance($this->kg, $this->location))->toBe('12.500');
});

it('menolak kuantitas yang melanggar presisi material', function () {
    $po = ($this->issuedPo)();

    expect(grValidationErrors(fn () => ($this->receive)($po, [$this->pcs->id => '2.5'])))->toHaveKey('lines.0.quantity')
        ->and(grValidationErrors(fn () => ($this->receive)($po, [$this->kg->id => '1.2345'])))->toHaveKey('lines.1.quantity')
        ->and(GoodsReceipt::count())->toBe(0);
});

it('menolak lokasi tidak dikenal, item di luar PO, item ganda, dan penerimaan kosong', function () {
    $po = ($this->issuedPo)();
    $other = ($this->issuedPo)();
    $lines = ($this->lines)($po, [$this->pcs->id => '1']);

    expect(grValidationErrors(fn () => $this->grService->receive($po, $this->warehouse, 99999, $lines)))
        ->toHaveKey('storage_location_id');

    $foreign = [['purchase_order_item_id' => $other->items->first()->id, 'quantity' => '1']];
    expect(grValidationErrors(fn () => $this->grService->receive($po, $this->warehouse, $this->location->id, $foreign)))
        ->toHaveKey('lines.0.purchase_order_item_id');

    $duplicate = [$lines[0], $lines[0]];
    expect(grValidationErrors(fn () => $this->grService->receive($po, $this->warehouse, $this->location->id, $duplicate)))
        ->toHaveKey('lines.1.purchase_order_item_id');

    expect(grValidationErrors(fn () => ($this->receive)($po, [])))->toHaveKey('lines')
        ->and(GoodsReceipt::count())->toBe(0);
});

it('kegagalan validasi tidak menghabiskan nomor GR', function () {
    $po = ($this->issuedPo)();

    grValidationErrors(fn () => ($this->receive)($po, [$this->pcs->id => '999']));

    expect(($this->receive)($po, [$this->pcs->id => '1'])->number)->toBe('GR-'.now()->year.'-0001');
});

// ---------------- Hak akses dan status ----------------
it('hanya gudang yang boleh menerima barang', function (UserRole $role) {
    $po = ($this->issuedPo)();
    $user = grUser($role, $this->staff->department_id);

    expect(fn () => $this->grService->receive($po, $user, $this->location->id, ($this->lines)($po, [$this->pcs->id => '1'])))
        ->toThrow(AuthorizationException::class)
        ->and(GoodsReceipt::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0);
})->with([UserRole::Staff, UserRole::Manager, UserRole::Purchasing, UserRole::Admin]);

it('PO draft, dibatalkan, atau selesai tidak bisa menerima barang', function (string $state) {
    $po = ($this->draftPo)();

    if ($state !== 'draft') {
        $this->poService->issue($po, $this->purchasing);
        $po = $po->fresh()->load('items');
    }

    if ($state === 'cancelled') {
        $this->poService->cancel($po, $this->purchasing);
    }

    if ($state === 'completed') {
        ($this->receive)($po, [$this->pcs->id => '10', $this->kg->id => '12.5']);
    }

    $po = $po->fresh()->load('items');

    expect(fn () => ($this->receive)($po, [$this->pcs->id => '1']))->toThrow(AuthorizationException::class);
})->with(['draft', 'cancelled', 'completed']);

// ---------------- Atomisitas ----------------
it('membatalkan seluruh penerimaan bila posting stok salah satu item gagal', function () {
    $po = ($this->issuedPo)();

    $real = new StockService();
    $calls = 0;

    $mock = Mockery::mock(StockService::class)->makePartial();
    $mock->shouldReceive('post')->andReturnUsing(function (...$args) use (&$calls, $real) {
        if (++$calls === 2) {
            throw new RuntimeException('posting stok gagal');
        }

        return $real->post(...$args);
    });

    $this->app->instance(StockService::class, $mock);
    $service = app(GoodsReceiptService::class);

    expect(fn () => $service->receive($po, $this->warehouse, $this->location->id, ($this->lines)($po, [
        $this->pcs->id => '10', $this->kg->id => '12.5',
    ])))->toThrow(RuntimeException::class);

    // Item pertama yang sempat diposting ikut dibatalkan
    expect(GoodsReceipt::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0)
        ->and(StockBalance::count())->toBe(0)
        ->and($po->fresh()->status)->toBe(PurchaseOrderStatus::Issued);

    foreach ($po->fresh()->items as $item) {
        expect(Quantity::compare($item->received_quantity, '0'))->toBe(0);
    }
});
