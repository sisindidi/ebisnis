<?php

namespace App\Filament\Admin\Resources\OrderResource\Pages;

use App\Filament\Admin\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderItem;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
            Actions\Action::make('delete_all_orders')
                ->label('Hapus Semua Pesanan')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                ->requiresConfirmation()
                ->modalHeading('Hapus Semua Data Pesanan?')
                ->modalDescription('Seluruh riwayat pesanan dan rincian item pesanan dari semua stan akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.')
                ->modalSubmitActionLabel('Ya, Hapus Semua')
                ->action(function (): void {
                    OrderItem::query()->delete();
                    Order::query()->delete();

                    Notification::make()
                        ->title('Seluruh data pesanan berhasil dihapus')
                        ->success()
                        ->send();
                }),
        ];
    }
}
