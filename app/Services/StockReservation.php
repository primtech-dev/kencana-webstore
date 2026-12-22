<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reservasi stok saat checkout webstore (tabel inventory dipakai bersama backoffice).
 *
 * - reserve(): menaikkan inventory.reserved untuk tiap item order; gagal bila available tidak cukup.
 *   Pengecekan + perubahan dilakukan dalam SATU UPDATE bersyarat, jadi dua checkout bersamaan
 *   tidak bisa sama-sama lolos (baris dikunci Postgres selama UPDATE).
 * - release(): melepas reservasi (pembayaran kedaluwarsa / dibatalkan).
 * - Penanda orders.meta.stock_reserved menjaga agar order lama (tanpa reservasi) tidak melepas
 *   reservasi order lain. Backoffice (InventoryService) memakai penanda yang sama saat kirim / batal.
 *
 * Wajib dipanggil di dalam DB::transaction milik pemanggil.
 */
class StockReservation
{
    public const FLAG = 'stock_reserved';

    /** @throws StockUnavailableException */
    public function reserve(Order $order): void
    {
        $order->loadMissing('items');

        // Urut per variant_id agar urutan lock konsisten antar transaksi (anti-deadlock).
        $items = $this->aggregate($order);

        foreach ($items as $variantId => $qty) {
            $row = DB::selectOne(
                'UPDATE inventory
                    SET reserved = reserved + ?,
                        available = GREATEST(on_hand - (reserved + ?), 0),
                        updated_at = now()
                  WHERE variant_id = ? AND branch_id = ? AND deleted_at IS NULL
                    AND (on_hand - reserved) >= ?
              RETURNING on_hand',
                [$qty, $qty, $variantId, $order->branch_id, $qty]
            );

            if (! $row) {
                $name = $order->items->firstWhere('variant_id', $variantId)?->product_name ?? ('varian #' . $variantId);
                $available = DB::table('inventory')
                    ->where('variant_id', $variantId)->where('branch_id', $order->branch_id)->whereNull('deleted_at')
                    ->selectRaw('GREATEST(on_hand - reserved, 0) AS free')->value('free') ?? 0;

                throw new StockUnavailableException($name, (float) $available, (float) $qty);
            }

            $this->movement($order, $variantId, (string) $row->on_hand, 'order_reserved', ['reserved' => (string) $qty]);
        }

        $this->setFlag($order, true);
    }

    public function release(Order $order): void
    {
        $meta = $order->meta ?? [];
        if (empty($meta[self::FLAG])) {
            return;
        }

        $order->loadMissing('items');

        foreach ($this->aggregate($order) as $variantId => $qty) {
            $row = DB::selectOne(
                'UPDATE inventory
                    SET reserved = GREATEST(reserved - ?, 0),
                        available = GREATEST(on_hand - GREATEST(reserved - ?, 0), 0),
                        updated_at = now()
                  WHERE variant_id = ? AND branch_id = ? AND deleted_at IS NULL
              RETURNING on_hand',
                [$qty, $qty, $variantId, $order->branch_id]
            );

            if ($row) {
                $this->movement($order, $variantId, (string) $row->on_hand, 'order_unreserved', ['released' => (string) $qty]);
            }
        }

        $this->setFlag($order, false);
    }

    /** @return array<int, int> variant_id => total qty, urut variant_id */
    private function aggregate(Order $order): array
    {
        $totals = [];
        foreach ($order->items as $item) {
            if (! $item->variant_id) {
                throw new RuntimeException("Item \"{$item->product_name}\" tidak terhubung ke varian produk.");
            }
            $totals[$item->variant_id] = ($totals[$item->variant_id] ?? 0) + (int) $item->line_quantity;
        }
        ksort($totals);

        return $totals;
    }

    private function movement(Order $order, int $variantId, string $onHand, string $reason, array $metadata): void
    {
        DB::table('stock_movements')->insert([
            'variant_id' => $variantId,
            'branch_id' => $order->branch_id,
            'change' => '0.00',
            'resulting_on_hand' => $onHand,
            'reason' => $reason,
            'reference_type' => 'order',
            'reference_id' => $order->public_id,
            'performed_by' => null,
            'metadata' => json_encode($metadata + ['order_id' => $order->id, 'source' => 'webstore']),
            'created_at' => now(),
        ]);
    }

    private function setFlag(Order $order, bool $value): void
    {
        $meta = $order->meta ?? [];
        $meta[self::FLAG] = $value;
        $order->meta = $meta;
        $order->save();
    }
}
