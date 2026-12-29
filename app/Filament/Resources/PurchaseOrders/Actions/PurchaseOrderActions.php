<?php

namespace App\Filament\Resources\PurchaseOrders\Actions;

use App\Filament\Resources\GoodsReceipts\GoodsReceiptResource;
use App\Filament\Support\ServiceActionRunner;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\GoodsReceiptService;
use App\Services\PurchaseOrderService;
use App\Support\Quantity;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/** Tombol Terbitkan, Batalkan, dan Terima Barang (tampil sesuai Policy, ditegakkan oleh service). */
class PurchaseOrderActions
{
    public static function issue(?Closure $onSuccess = null): Action
    {
        return Action::make('issue')
            ->label('Terbitkan')
            ->icon('heroicon-o-paper-airplane')
            ->color('info')
            ->requiresConfirmation()
            ->modalHeading('Terbitkan Purchase Order?')
            ->modalDescription('PO yang diterbitkan siap menerima barang dari vendor.')
            ->visible(fn (PurchaseOrder $record): bool => Gate::allows('issue', $record))
            ->action(fn (PurchaseOrder $record) => ServiceActionRunner::run(
                fn () => app(PurchaseOrderService::class)->issue($record, self::actor()),
                'PO diterbitkan',
                $onSuccess,
            ));
    }

    public static function cancel(?Closure $onSuccess = null): Action
    {
        return Action::make('cancel')
            ->label('Batalkan')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Batalkan Purchase Order?')
            ->modalDescription('PR asal tetap berstatus "Menjadi PO" dan tidak dapat dibuatkan PO baru.')
            ->visible(fn (PurchaseOrder $record): bool => Gate::allows('cancel', $record))
            ->action(fn (PurchaseOrder $record) => ServiceActionRunner::run(
                fn () => app(PurchaseOrderService::class)->cancel($record, self::actor()),
                'PO dibatalkan',
                $onSuccess,
            ));
    }

    /**
     * Gudang mencatat penerimaan barang terhadap PO yang sudah terbit. Kuantitas terisi otomatis
     * dengan sisa PO; ubah untuk penerimaan sebagian, atau kosongkan/isi 0 untuk item yang belum datang.
     */
    public static function receive(): Action
    {
        return Action::make('receive')
            ->label('Terima Barang')
            ->icon('heroicon-o-inbox-arrow-down')
            ->color('success')
            ->modalHeading('Terima Barang (Goods Receipt)')
            ->modalDescription('Kuantitas terisi otomatis dengan sisa PO. Ubah untuk penerimaan sebagian, atau kosongkan/isi 0 untuk item yang belum diterima.')
            ->modalSubmitActionLabel('Simpan Penerimaan')
            ->fillForm(function (PurchaseOrder $record): array {
                $rows = [];

                foreach ($record->items()->with('material')->get() as $item) {
                    $remaining = Quantity::sub($item->quantity, $item->received_quantity);

                    if (Quantity::compare($remaining, '0') <= 0) {
                        continue;
                    }

                    $rows[] = [
                        'purchase_order_item_id' => $item->id,
                        'material' => "{$item->material->code} - {$item->material->name}",
                        'remaining' => Quantity::plain($remaining).' '.$item->material->base_uom,
                        'quantity' => Quantity::plain($remaining),
                    ];
                }

                return ['receipt_date' => now()->toDateString(), 'lines' => $rows];
            })
            ->schema([
                Select::make('storage_location_id')
                    ->label('Lokasi penyimpanan')
                    ->options(fn (): array => StorageLocation::query()
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(fn (StorageLocation $location): array => [$location->id => "{$location->code} - {$location->name}"])
                        ->all())
                    ->searchable()
                    ->required(),
                DatePicker::make('receipt_date')
                    ->label('Tanggal penerimaan')
                    ->native(false)
                    ->displayFormat('d M Y')
                    ->required(),
                TextInput::make('delivery_note_number')
                    ->label('No. surat jalan vendor')
                    ->maxLength(50),
                Repeater::make('lines')
                    ->label('Barang diterima')
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->columns(3)
                    ->schema([
                        Hidden::make('purchase_order_item_id'),
                        TextInput::make('material')
                            ->label('Material')
                            ->disabled()
                            ->dehydrated(false),
                        TextInput::make('remaining')
                            ->label('Sisa PO')
                            ->disabled()
                            ->dehydrated(false),
                        TextInput::make('quantity')
                            ->label('Diterima sekarang')
                            ->numeric()
                            ->minValue(0)
                            ->step('any'),
                    ]),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->maxLength(1000)
                    ->rows(2),
            ])
            ->visible(fn (PurchaseOrder $record): bool => Gate::allows('receive', $record))
            ->action(function (array $data, PurchaseOrder $record, $livewire): void {
                $lines = collect($data['lines'] ?? [])
                    ->map(fn (array $row): array => [
                        'purchase_order_item_id' => $row['purchase_order_item_id'] ?? null,
                        'quantity' => $row['quantity'] ?? null,
                    ])
                    ->values()
                    ->all();

                $receipt = null;

                $saved = ServiceActionRunner::run(function () use (&$receipt, $record, $data, $lines): void {
                    $receipt = app(GoodsReceiptService::class)->receive(
                        $record,
                        self::actor(),
                        $data['storage_location_id'] ?? null,
                        $lines,
                        [
                            'receipt_date' => $data['receipt_date'] ?? null,
                            'delivery_note_number' => $data['delivery_note_number'] ?? null,
                            'notes' => $data['notes'] ?? null,
                        ],
                    );
                }, 'Penerimaan barang tersimpan');

                if ($saved && $receipt instanceof GoodsReceipt) {
                    $livewire->redirect(GoodsReceiptResource::getUrl('view', ['record' => $receipt]));
                }
            });
    }

    private static function actor(): User
    {
        $user = Auth::user();

        assert($user instanceof User);

        return $user;
    }
}
