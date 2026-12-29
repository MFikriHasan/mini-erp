<?php

namespace App\Filament\Resources\GoodsReceipts\Pages;

use App\Filament\Resources\GoodsReceipts\GoodsReceiptResource;
use App\Filament\Resources\GoodsReceipts\Schemas\GoodsReceiptForm;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewGoodsReceipt extends ViewRecord
{
    protected static string $resource = GoodsReceiptResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return GoodsReceiptForm::fillItems($data, $this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewPurchaseOrder')
                ->label('Lihat PO')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('view', $this->getRecord()->purchaseOrder))
                ->url(fn (): string => PurchaseOrderResource::getUrl('view', ['record' => $this->getRecord()->purchaseOrder])),
        ];
    }
}
