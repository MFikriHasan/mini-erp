<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Models\Material;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Satu-satunya pintu perubahan stok.
 *
 *  - stock_movements (ledger) bersifat append-only: baris tidak pernah diubah atau dihapus.
 *  - stock_balances adalah ringkasan yang SELALU harus sama dengan SUM(ledger); diubah hanya di sini,
 *    di dalam transaksi, dengan baris saldo terkunci (lockForUpdate).
 *  - Stok tidak boleh negatif.
 *  - Seluruh hitungan memakai bcmath lewat App\Support\Quantity (bukan float).
 *
 * post() tidak memeriksa Policy: pemanggilnya (mis. GoodsReceiptService) yang bertanggung jawab
 * atas otorisasi. reverse() memeriksa Policy karena dapat dipanggil langsung.
 */
class StockService
{
    /**
     * Mencatat penerimaan (GR) atau pengeluaran (GI).
     *
     * @param  string|int|float  $quantity  selalu positif; tanda ditentukan oleh jenis pergerakan
     * @param  Model  $reference  dokumen sumber (mis. GoodsReceiptItem)
     */
    public function post(
        MovementType $type,
        Material $material,
        StorageLocation $location,
        string|int|float $quantity,
        User $actor,
        Model $reference,
    ): StockMovement {
        if ($type === MovementType::Reversal) {
            throw new InvalidArgumentException('Gunakan reverse() untuk membalik pergerakan stok.');
        }

        $quantity = trim((string) $quantity);

        if ($message = Quantity::error($quantity, (int) $material->qty_decimals, "Kuantitas {$material->name} ({$material->base_uom})")) {
            throw ValidationException::withMessages(['quantity' => $message]);
        }

        $signed = $type->sign() === -1
            ? Quantity::negate($quantity)
            : Quantity::add($quantity, 0);

        return DB::transaction(fn () => $this->apply(
            $material,
            $location,
            $signed,
            $type,
            $actor,
            $reference->getMorphClass(),
            $reference->getKey(),
        ));
    }

    /**
     * Membalik satu pergerakan dengan baris baru berkuantitas berlawanan. Baris asli tidak disentuh.
     *
     * Ini koreksi tingkat ledger. Pembatalan dokumen (mis. GR yang juga harus mengembalikan
     * kuantitas diterima pada PO) belum tersedia dan menjadi pengembangan lanjutan.
     */
    public function reverse(StockMovement $movement, User $actor): StockMovement
    {
        Gate::forUser($actor)->authorize('reverse', $movement);

        return DB::transaction(function () use ($movement, $actor) {
            // Kunci baris asli agar dua pembalikan serentak tidak lolos bersamaan
            $locked = StockMovement::query()->whereKey($movement->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->movement_type === MovementType::Reversal) {
                throw ValidationException::withMessages(['movement' => 'Baris pembalik tidak dapat dibalik lagi.']);
            }

            if ($locked->reversal()->exists()) {
                throw ValidationException::withMessages(['movement' => 'Pergerakan stok ini sudah dibalik.']);
            }

            return $this->apply(
                $locked->material,
                $locked->storageLocation,
                Quantity::negate($locked->quantity),
                MovementType::Reversal,
                $actor,
                $locked->reference_type,
                $locked->reference_id,
                $locked->id,
            );
        });
    }

    /** Saldo saat ini ("0.000" bila belum pernah ada pergerakan). */
    public function balance(Material $material, StorageLocation $location): string
    {
        $value = StockBalance::query()
            ->where('material_id', $material->id)
            ->where('storage_location_id', $location->id)
            ->value('quantity');

        return Quantity::add($value, 0);
    }

    /**
     * Pemeriksaan integritas: setiap saldo harus sama dengan jumlah ledger-nya.
     *
     * @return array<int, array{material_id: int, storage_location_id: int, balance: string, ledger: string}>
     */
    public function inconsistencies(): array
    {
        $ledger = StockMovement::query()
            ->selectRaw('material_id, storage_location_id, SUM(quantity) as total')
            ->groupBy('material_id', 'storage_location_id')
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->material_id}:{$row->storage_location_id}" => Quantity::add($row->total, 0)]);

        $balances = StockBalance::query()
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->material_id}:{$row->storage_location_id}" => Quantity::add($row->quantity, 0)]);

        $problems = [];

        foreach ($ledger->keys()->merge($balances->keys())->unique() as $key) {
            $ledgerTotal = $ledger[$key] ?? '0.000';
            $balance = $balances[$key] ?? '0.000';

            if (Quantity::compare($ledgerTotal, $balance) !== 0) {
                [$materialId, $locationId] = array_map('intval', explode(':', $key));

                $problems[] = [
                    'material_id' => $materialId,
                    'storage_location_id' => $locationId,
                    'balance' => $balance,
                    'ledger' => $ledgerTotal,
                ];
            }
        }

        return $problems;
    }

    /**
     * Menulis satu baris ledger dan memperbarui saldo. Harus dipanggil di dalam transaksi.
     */
    private function apply(
        Material $material,
        StorageLocation $location,
        string $signed,
        MovementType $type,
        User $actor,
        string $referenceType,
        int|string $referenceId,
        ?int $reversalOfId = null,
    ): StockMovement {
        $balance = $this->lockedBalance($material->id, $location->id);
        $newBalance = Quantity::add($balance->quantity, $signed);

        if (Quantity::compare($newBalance, '0') < 0) {
            $needed = Quantity::plain(Quantity::negate($signed));
            $available = Quantity::plain($balance->quantity);

            throw ValidationException::withMessages([
                'quantity' => "Stok {$material->name} di {$location->name} tidak mencukupi (tersedia {$available}, dibutuhkan {$needed}).",
            ]);
        }

        $balance->forceFill(['quantity' => $newBalance])->save();

        return StockMovement::create([
            'material_id' => $material->id,
            'storage_location_id' => $location->id,
            'movement_type' => $type,
            'quantity' => $signed,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reversal_of_id' => $reversalOfId,
            'posted_by' => $actor->id,
            'posted_at' => now(),
        ]);
    }

    /** Memastikan baris saldo ada (aman bila dibuat bersamaan), lalu mengunci untuk diubah. */
    private function lockedBalance(int $materialId, int $locationId): StockBalance
    {
        DB::table('stock_balances')->insertOrIgnore([
            'material_id' => $materialId,
            'storage_location_id' => $locationId,
            'quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return StockBalance::query()
            ->where('material_id', $materialId)
            ->where('storage_location_id', $locationId)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
