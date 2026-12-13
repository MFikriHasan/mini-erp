<?php

use App\Enums\MovementType;
use App\Enums\UserRole;
use App\Models\Material;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\StockService;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

// Hapus baris ini bila Pest.php sudah menerapkan RefreshDatabase untuk folder Feature
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = app(StockService::class);

    $this->warehouse = User::factory()->create(['role' => UserRole::Warehouse]);
    $this->pcs = Material::create(['code' => 'MAT-001', 'name' => 'Baut', 'base_uom' => 'PCS', 'qty_decimals' => 0, 'min_stock' => 0]);
    $this->kg = Material::create(['code' => 'MAT-008', 'name' => 'Plat Baja', 'base_uom' => 'KG', 'qty_decimals' => 3, 'min_stock' => 0]);
    $this->loc1 = StorageLocation::create(['code' => 'GD-01', 'name' => 'Gudang Utama']);
    $this->loc2 = StorageLocation::create(['code' => 'GD-02', 'name' => 'Gudang Suku Cadang']);

    // Dokumen sumber tiruan: pada test ini cukup model apa pun sebagai referensi polimorfik
    $this->receive = fn (Material $material, string $quantity, ?StorageLocation $location = null) => $this->service->post(
        MovementType::GoodsReceipt, $material, $location ?? $this->loc1, $quantity, $this->warehouse, $material,
    );

    $this->issue = fn (Material $material, string $quantity, ?StorageLocation $location = null) => $this->service->post(
        MovementType::GoodsIssue, $material, $location ?? $this->loc1, $quantity, $this->warehouse, $material,
    );
});

// ---------------- Penerimaan dan pengeluaran ----------------
it('penerimaan mencatat baris ledger dan menambah saldo', function () {
    $movement = ($this->receive)($this->kg, '12.5');

    expect($movement->quantity)->toBe('12.500')
        ->and($movement->movement_type)->toBe(MovementType::GoodsReceipt)
        ->and($movement->posted_by)->toBe($this->warehouse->id)
        ->and($this->service->balance($this->kg, $this->loc1))->toBe('12.500')
        ->and(StockMovement::count())->toBe(1);
});

it('pengeluaran mencatat kuantitas negatif dan mengurangi saldo', function () {
    ($this->receive)($this->kg, '10');
    $movement = ($this->issue)($this->kg, '3.25');

    expect($movement->quantity)->toBe('-3.250')
        ->and($this->service->balance($this->kg, $this->loc1))->toBe('6.750');
});

it('menolak kuantitas yang melanggar presisi material tanpa mengubah apa pun', function () {
    expect(fn () => ($this->receive)($this->pcs, '2.5'))->toThrow(ValidationException::class)
        ->and(fn () => ($this->receive)($this->kg, '1.2345'))->toThrow(ValidationException::class)
        ->and(fn () => ($this->receive)($this->kg, '0'))->toThrow(ValidationException::class)
        ->and(fn () => ($this->receive)($this->kg, '-1'))->toThrow(ValidationException::class)
        ->and(StockMovement::count())->toBe(0)
        ->and(StockBalance::count())->toBe(0);
});

it('stok tidak boleh negatif', function () {
    ($this->receive)($this->kg, '5');

    expect(fn () => ($this->issue)($this->kg, '5.001'))->toThrow(ValidationException::class)
        ->and($this->service->balance($this->kg, $this->loc1))->toBe('5.000')
        ->and(StockMovement::count())->toBe(1);

    // Tepat menghabiskan stok diperbolehkan
    ($this->issue)($this->kg, '5');

    expect($this->service->balance($this->kg, $this->loc1))->toBe('0.000');
});

it('pengeluaran dari lokasi yang belum pernah menerima stok ditolak dan tidak meninggalkan baris saldo', function () {
    expect(fn () => ($this->issue)($this->kg, '1', $this->loc2))->toThrow(ValidationException::class)
        ->and(StockBalance::count())->toBe(0);
});

it('saldo dipisahkan per lokasi', function () {
    ($this->receive)($this->kg, '10', $this->loc1);
    ($this->receive)($this->kg, '4', $this->loc2);

    expect($this->service->balance($this->kg, $this->loc1))->toBe('10.000')
        ->and($this->service->balance($this->kg, $this->loc2))->toBe('4.000');

    // Stok di lokasi lain tidak bisa dipakai menutup kekurangan
    expect(fn () => ($this->issue)($this->kg, '10.5', $this->loc2))->toThrow(ValidationException::class);
});

// ---------------- Ketepatan angka ----------------
it('sepuluh kali 0.1 tepat sama dengan 1', function () {
    foreach (range(1, 10) as $_) {
        ($this->receive)($this->kg, '0.1');
    }

    expect($this->service->balance($this->kg, $this->loc1))->toBe('1.000')
        ->and($this->service->inconsistencies())->toBe([]);
});

it('saldo selalu sama dengan jumlah ledger setelah banyak transaksi pecahan', function () {
    foreach (['12.345', '0.655', '3.1', '2.222'] as $quantity) {
        ($this->receive)($this->kg, $quantity);
    }

    foreach (['1.5', '0.005'] as $quantity) {
        ($this->issue)($this->kg, $quantity);
    }

    // 12.345 + 0.655 + 3.1 + 2.222 - 1.5 - 0.005 = 16.817
    expect($this->service->balance($this->kg, $this->loc1))->toBe('16.817')
        ->and(Quantity::compare(StockMovement::sum('quantity'), '16.817'))->toBe(0)
        ->and($this->service->inconsistencies())->toBe([]);
});

it('pemeriksaan integritas mendeteksi saldo yang menyimpang dari ledger', function () {
    ($this->receive)($this->kg, '10');

    StockBalance::query()->update(['quantity' => '99.000']);

    $problems = $this->service->inconsistencies();

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['material_id'])->toBe($this->kg->id)
        ->and($problems[0]['balance'])->toBe('99.000')
        ->and($problems[0]['ledger'])->toBe('10.000');
});

// ---------------- Pembalikan (reversal) ----------------
it('pembalikan mengembalikan saldo dengan baris baru dan tidak mengubah baris asli', function () {
    $original = ($this->receive)($this->pcs, '10');

    $reversal = $this->service->reverse($original, $this->warehouse);

    expect($reversal->movement_type)->toBe(MovementType::Reversal)
        ->and($reversal->quantity)->toBe('-10.000')
        ->and($reversal->reversal_of_id)->toBe($original->id)
        ->and($original->fresh()->quantity)->toBe('10.000')
        ->and($original->fresh()->reversal->is($reversal))->toBeTrue()
        ->and($this->service->balance($this->pcs, $this->loc1))->toBe('0.000')
        ->and(StockMovement::count())->toBe(2)
        ->and($this->service->inconsistencies())->toBe([]);
});

it('pergerakan hanya bisa dibalik satu kali dan baris pembalik tidak bisa dibalik', function () {
    $original = ($this->receive)($this->pcs, '10');
    $reversal = $this->service->reverse($original, $this->warehouse);

    expect(fn () => $this->service->reverse($original, $this->warehouse))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->reverse($reversal, $this->warehouse))->toThrow(ValidationException::class)
        ->and(StockMovement::count())->toBe(2);
});

it('selain gudang tidak boleh membalik pergerakan', function (UserRole $role) {
    $original = ($this->receive)($this->pcs, '10');
    $user = User::factory()->create(['role' => $role]);

    expect(fn () => $this->service->reverse($original, $user))->toThrow(AuthorizationException::class)
        ->and(StockMovement::count())->toBe(1);
})->with([UserRole::Staff, UserRole::Manager, UserRole::Purchasing, UserRole::Admin]);

it('penerimaan tidak bisa dibalik bila stoknya sudah terpakai', function () {
    $original = ($this->receive)($this->pcs, '10');
    ($this->issue)($this->pcs, '8');

    expect(fn () => $this->service->reverse($original, $this->warehouse))->toThrow(ValidationException::class)
        ->and($this->service->balance($this->pcs, $this->loc1))->toBe('2.000')
        ->and(StockMovement::count())->toBe(2);
});

it('database menjamin satu baris hanya dibalik sekali', function () {
    $original = ($this->receive)($this->pcs, '10');
    $this->service->reverse($original, $this->warehouse);

    // Menulis baris pembalik kedua langsung ke database harus ditolak oleh unique constraint
    expect(fn () => StockMovement::create([
        'material_id' => $this->pcs->id,
        'storage_location_id' => $this->loc1->id,
        'movement_type' => MovementType::Reversal,
        'quantity' => '-10.000',
        'reference_type' => $original->reference_type,
        'reference_id' => $original->reference_id,
        'reversal_of_id' => $original->id,
        'posted_by' => $this->warehouse->id,
        'posted_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('post menolak jenis pergerakan reversal', function () {
    expect(fn () => $this->service->post(MovementType::Reversal, $this->pcs, $this->loc1, '1', $this->warehouse, $this->pcs))
        ->toThrow(InvalidArgumentException::class);
});
