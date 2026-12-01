<?php

namespace App\Models;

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