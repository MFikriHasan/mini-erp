<?php

namespace App\Filament\Resources\GoodsReceipts\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class GoodsReceiptsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')
                    ->label('Nomor GR')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('purchaseOrder.number')
                    ->label('Asal PO')
                    ->searchable(),
                TextColumn::make('purchaseOrder.vendor.name')
                    ->label('Vendor'),
                TextColumn::make('storageLocation.name')
                    ->label('Lokasi'),
                TextColumn::make('receiver.name')
                    ->label('Diterima oleh'),
                TextColumn::make('items_count')
                    ->label('Item')
                    ->counts('items')
                    ->alignCenter(),
                TextColumn::make('receipt_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
