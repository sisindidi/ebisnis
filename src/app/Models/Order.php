<?php

namespace App\Models;

use App\Services\WebPushService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = ['outlet_id', 'order_code', 'order_type', 'service_type', 'total_price', 'status'];

    protected static function booted(): void
    {
        static::deleting(function (Order $order): void {
            $order->items()->delete();
        });

        static::updated(function (Order $order): void {
            if ($order->wasChanged('status') && $order->status === 'ready') {
                try {
                    $outletName = $order->outlet?->name ?? 'Kantin Esa Corner';
                    app(WebPushService::class)->sendOrderReadyNotification(
                        (string) $order->order_code,
                        (string) $outletName
                    );
                } catch (\Throwable) {
                    // Never block order status update if push delivery fails
                }
            }
        });
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}