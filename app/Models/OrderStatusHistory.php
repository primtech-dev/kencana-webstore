<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Riwayat perubahan status order. Ditulis oleh backoffice (user_id = admin) dan webhook
 * pembayaran (user_id null = sistem); webstore hanya membacanya untuk ditampilkan ke pelanggan.
 */
class OrderStatusHistory extends Model
{
    public $timestamps = false;

    protected $table = 'order_status_histories';

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
