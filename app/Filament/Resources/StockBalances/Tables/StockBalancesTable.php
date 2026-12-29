<?php

namespace App\Filament\Resources\StockBalances\Tables;

use App\Models\StockBalance;
use App\Support\Quantity;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockBalancesTable
{
    private const BELOW_MINIMUM = 'Di bawah minimum';

    private const OK = 'Aman';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['material', 'storageLocation']))
            ->defaultSort('material_id')
            ->columns([
                TextColumn::make('material.code')
                    ->label('Kode'),
                TextColumn::make('material.name')
                    ->label('Material'),
                TextColumn::make('storageLocation.name')
                    ->label('Lokasi'),
                TextColumn::make('quantity')
                    ->label('Saldo')
                    ->formatStateUsing(fn ($state, StockBalance $record): string => Quantity::format($state, (int) $record->material->qty_decimals).' '.$record->material->base_uom)
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('minimum')
                    ->label('Minimum')
                    ->state(fn (StockBalance $record): string => Quantity::format($record->material->min_stock, (int) $record->material->qty_decimals).' '.$record->material->base_uom)
                    ->alignEnd(),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (StockBalance $record): string => self::isBelowMinimum($record) ? self::BELOW_MINIMUM : self::OK)
                    ->badge()
                    ->color(fn (string $state): string => $state === self::OK ? 'success' : 'danger'),
            ])
            ->filters([
                Filter::make('below_minimum')
                    ->label('Hanya yang di bawah minimum')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'material',
                        fn (Builder $material) => $material->whereColumn('stock_balances.quantity', '<', 'materials.min_stock'),
                    )),
                SelectFilter::make('storage_location_id')
                    ->label('Lokasi')
                    ->relationship('storageLocation', 'name'),
                SelectFilter::make('material_id')
                    ->label('Material')
                    ->relationship('material', 'name')
                    ->searchable(),
            ]);
    }

    private static function isBelowMinimum(StockBalance $balance): bool
    {
        return Quantity::compare($balance->quantity, $balance->material->min_stock) < 0;
    }
}
