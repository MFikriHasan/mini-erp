<?php

namespace App\Filament\Resources\StockMovements\Tables;

use App\Enums\MovementType;
use App\Models\GoodsReceiptItem;
use App\Models\StockMovement;
use App\Support\Quantity;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->select('stock_movements.*')
                // Saldo berjalan dihitung database: jumlah kumulatif per material dan lokasi
                ->selectRaw('SUM(stock_movements.quantity) OVER (PARTITION BY stock_movements.material_id, stock_movements.storage_location_id ORDER BY stock_movements.posted_at, stock_movements.id) AS running_balance')
                ->with([
                    'material',
                    'storageLocation',
                    'poster',
                    'reference' => fn (MorphTo $morph) => $morph->morphWith([GoodsReceiptItem::class => ['goodsReceipt']]),
                ]))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('posted_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('material.name')
                    ->label('Material'),
                TextColumn::make('storageLocation.name')
                    ->label('Lokasi'),
                TextColumn::make('movement_type')
                    ->label('Jenis')
                    ->badge(),
                TextColumn::make('document')
                    ->label('Dokumen')
                    ->state(fn (StockMovement $record): ?string => $record->reference instanceof GoodsReceiptItem
                        ? $record->reference->goodsReceipt?->number
                        : null),
                TextColumn::make('quantity')
                    ->label('Masuk / keluar')
                    ->formatStateUsing(function ($state, StockMovement $record): string {
                        $sign = Quantity::compare($state, '0') > 0 ? '+' : '';

                        return $sign.Quantity::format($state, (int) $record->material->qty_decimals).' '.$record->material->base_uom;
                    })
                    ->color(fn ($state): string => Quantity::compare($state, '0') < 0 ? 'danger' : 'success')
                    ->alignEnd(),
                TextColumn::make('running_balance')
                    ->label('Saldo berjalan')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => Quantity::format($state, (int) $record->material->qty_decimals).' '.$record->material->base_uom)
                    ->alignEnd(),
                TextColumn::make('poster.name')
                    ->label('Dicatat oleh')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            // Hanya filter yang selaras dengan pembagian saldo berjalan (material dan lokasi).
            // Filter jenis atau tanggal akan membuat saldo berjalan menghitung sebagian baris saja.
            ->filters([
                SelectFilter::make('material_id')
                    ->label('Material')
                    ->relationship('material', 'name')
                    ->searchable(),
                SelectFilter::make('storage_location_id')
                    ->label('Lokasi')
                    ->relationship('storageLocation', 'name'),
            ]);
    }
}
