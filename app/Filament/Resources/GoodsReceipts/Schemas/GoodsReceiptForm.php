<?php

namespace App\Filament\Resources\GoodsReceipts\Schemas;

use App\Models\GoodsReceipt;
use App\Support\Quantity;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/** Tampilan baca-saja GR (halaman View menonaktifkan seluruh field). */
class GoodsReceiptForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Penerimaan')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('number')
                            ->label('Nomor GR'),

                        TextInput::make('po_number')
                            ->label('Asal PO')
                            ->afterStateHydrated(fn (TextInput $component, ?Model $record) => $component->state($record?->purchaseOrder?->number)),

                        TextInput::make('vendor_name')
                            ->label('Vendor')
                            ->afterStateHydrated(fn (TextInput $component, ?Model $record) => $component->state($record?->purchaseOrder?->vendor?->name)),

                        TextInput::make('location_name')
                            ->label('Lokasi penyimpanan')
                            ->afterStateHydrated(fn (TextInput $component, ?Model $record) => $component->state($record?->storageLocation?->name)),

                        DatePicker::make('receipt_date')
                            ->label('Tanggal penerimaan')
                            ->native(false)
                            ->displayFormat('d M Y'),

                        TextInput::make('receiver_name')
                            ->label('Diterima oleh')
                            ->afterStateHydrated(fn (TextInput $component, ?Model $record) => $component->state($record?->receiver?->name)),

                        TextInput::make('delivery_note_number')
                            ->label('No. surat jalan vendor'),

                        Textarea::make('notes')
                            ->label('Catatan')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),

                Section::make('Barang diterima')
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->columns(2)
                            ->schema([
                                TextInput::make('material')->label('Material'),
                                TextInput::make('quantity')->label('Kuantitas diterima'),
                            ]),
                    ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fillItems(array $data, GoodsReceipt $record): array
    {
        $data['items'] = $record->items()->with('material')->get()->map(fn ($item): array => [
            'material' => "{$item->material->code} - {$item->material->name}",
            'quantity' => Quantity::plain($item->quantity).' '.$item->material->base_uom,
        ])->all();

        return $data;
    }
}
