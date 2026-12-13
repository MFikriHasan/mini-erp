<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StorageLocation;
use App\Models\User;
use App\Support\Quantity;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Penerimaan barang (Goods Receipt) terhadap PO yang sudah terbit.
 *
 * Satu transaksi mencakup: kunci PO dan itemnya, validasi sisa, pembuatan GR, posting ledger stok,
 * pembaruan kuantitas diterima, dan pembaruan status PO. Bila salah satu langkah gagal,
 * semuanya dibatalkan.
 */
class GoodsReceiptService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly StockService $stock,
    ) {
    }

    /**
     * @param  array<int, array{purchase_order_item_id: int|string, quantity: string|int|float|null}>  $lines
     *                                                                                                          Baris dengan kuantitas kosong atau nol dilewati (penerimaan parsial).
     * @param  array{receipt_date?: ?string, delivery_note_number?: ?string, notes?: ?string}  $data
     */
    public function receive(
        PurchaseOrder $order,
        User $actor,
        int|string|null $storageLocationId,
        array $lines,
        array $data = [],
    ): GoodsReceipt {
        Gate::forUser($actor)->authorize('receive', $order);

        return DB::transaction(function () use ($order, $actor, $storageLocationId, $lines, $data) {
            $locked = PurchaseOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // Diperiksa ulang dengan status terbaru (dua penerimaan serentak tidak boleh sama-sama lolos)
            Gate::forUser($actor)->authorize('receive', $locked);

            $items = PurchaseOrderItem::query()
                ->where('purchase_order_id', $locked->id)
                ->with('material')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            [$location, $date, $rows] = $this->prepare($storageLocationId, $data, $lines, $items);

            $receipt = GoodsReceipt::create([
                'number' => $this->numbers->next(DocumentType::GoodsReceipt, $date),
                'purchase_order_id' => $locked->id,
                'storage_location_id' => $location->id,
                'received_by' => $actor->id,
                'receipt_date' => $date->toDateString(),
                'delivery_note_number' => $data['delivery_note_number'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($rows as [$item, $quantity]) {
                $receiptItem = $receipt->items()->create([
                    'purchase_order_item_id' => $item->id,
                    'material_id' => $item->material_id,
                    'quantity' => $quantity,
                ]);

                $this->stock->post(MovementType::GoodsReceipt, $item->material, $location, $quantity, $actor, $receiptItem);

                $item->forceFill(['received_quantity' => Quantity::add($item->received_quantity, $quantity)])->save();
            }

            $this->refreshOrderStatus($locked, $items);

            return $receipt->load('items');
        });
    }

    /**
     * Memeriksa lokasi, tanggal, dan seluruh baris (semua kesalahan dikumpulkan sekaligus).
     *
     * @param  Collection<int, PurchaseOrderItem>  $items
     * @return array{0: StorageLocation, 1: Carbon, 2: array<int, array{0: PurchaseOrderItem, 1: string}>}
     */
    private function prepare(int|string|null $storageLocationId, array $data, array $lines, Collection $items): array
    {
        $errors = [];

        $location = $storageLocationId ? StorageLocation::find($storageLocationId) : null;

        if (! $location) {
            $errors['storage_location_id'] = 'Lokasi penyimpanan tidak ditemukan.';
        }

        try {
            $date = isset($data['receipt_date']) ? Carbon::parse($data['receipt_date']) : now();
        } catch (InvalidFormatException) {
            $date = now();
            $errors['receipt_date'] = 'Tanggal penerimaan tidak valid.';
        }

        $rows = [];
        $seen = [];

        foreach (array_values($lines) as $index => $line) {
            $quantity = trim((string) ($line['quantity'] ?? ''));

            // Kosong atau nol berarti item ini tidak diterima pada penerimaan ini
            if ($quantity === '' || preg_match('/^0+(\.0+)?$/', $quantity)) {
                continue;
            }

            $item = $items->get($line['purchase_order_item_id'] ?? null);

            if (! $item) {
                $errors["lines.{$index}.purchase_order_item_id"] = 'Item tidak termasuk dalam PO ini.';

                continue;
            }

            if (isset($seen[$item->id])) {
                $errors["lines.{$index}.purchase_order_item_id"] = "Item {$item->material->name} muncul lebih dari sekali.";

                continue;
            }

            $seen[$item->id] = true;

            $label = "Kuantitas {$item->material->name} ({$item->material->base_uom})";

            if ($message = Quantity::error($quantity, (int) $item->material->qty_decimals, $label)) {
                $errors["lines.{$index}.quantity"] = $message;

                continue;
            }

            $remaining = Quantity::sub($item->quantity, $item->received_quantity);

            if (Quantity::compare($quantity, $remaining) > 0) {
                $errors["lines.{$index}.quantity"] = "{$label} melebihi sisa PO (".Quantity::plain($remaining).').';

                continue;
            }

            $rows[] = [$item, Quantity::add($quantity, 0)];
        }

        if ($rows === [] && $errors === []) {
            $errors['lines'] = 'Minimal satu item dengan kuantitas lebih dari 0 harus diterima.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$location, $date, $rows];
    }

    /**
     * Semua item terpenuhi: Completed. Selain itu: PartiallyReceived.
     *
     * @param  Collection<int, PurchaseOrderItem>  $items
     */
    private function refreshOrderStatus(PurchaseOrder $order, Collection $items): void
    {
        $complete = $items->every(fn (PurchaseOrderItem $item): bool => Quantity::compare($item->quantity, $item->received_quantity) <= 0);

        $target = $complete ? PurchaseOrderStatus::Completed : PurchaseOrderStatus::PartiallyReceived;

        if ($order->status === $target) {
            return;
        }

        if (! $order->status->canTransitionTo($target)) {
            throw new LogicException("Transisi status PO {$order->status->value} ke {$target->value} tidak sah.");
        }

        $order->forceFill(['status' => $target])->save();
    }
}
