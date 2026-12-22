<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Carts;
use App\Models\Cart_Items;
use App\Models\ProductVariant;
use App\Models\Product;
use App\Models\Branches;
use App\Models\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class CartController extends Controller
{

    // public function index()
    // {
    //     $keranjang = Carts::where('customer_id', Auth::guard('customer')->id())->where('items', '!=', '[]')->with('items')->get();

    //     $total_harga_global = 0;

    //     foreach ($keranjang as $cart) {
    //         // Kita dapat langsung memanggil 'subtotal' pada koleksi items 
    //         // karena accessor sudah didefinisikan di model Cart_Items.
    //         $total_harga_global += $cart->items->sum('subtotal');
    //     }

    //     return view('frontend.keranjang', compact('keranjang'), compact('total_harga_global'));
    // }

   public function index()
{
    $customer_id = Auth::guard('customer')->id();

    if (!$customer_id) {
        return redirect()->route('login')->with('error', 'Anda harus login terlebih dahulu.');
    }

    // 1. Retrieve all carts for the customer with their items
    $keranjang = Carts::where('customer_id', $customer_id)
        ->with('items')
        ->get();

    // 2. Filter the collection: Keep only carts where the 'items' relation is not empty.
    $keranjang = $keranjang->filter(function ($cart) {
        return $cart->items->isNotEmpty();
    });
    // Note: The 'items' relation is already loaded due to the 'with('items')' above.
    // $cart->items will be a Collection object, and you use the 'isNotEmpty()' method.

    // 3. Recalculate the global total based on the filtered collection
    $total_harga_global = $keranjang->sum(function ($cart) {
        return $cart->items ? $cart->items->sum('subtotal') : 0;
    });

    return view('frontend.keranjang', compact('keranjang', 'total_harga_global'));
}


    public function addToCart(Request $request)
    {
        // dd($request->all());
        // 1. Validasi Input
        $request->validate([
            'variant_id' => 'required|exists:product_variants,id',
            'quantity' => 'required|integer|min:1|max:100', // Sesuai batasan di JS
            'branch_id' => 'required|exists:branches,id',
            // Asumsi: customer_id diambil dari user yang sedang login
        ]);

        $customerId = Auth::guard('customer')->id(); // Asumsi: Guard 'customer'
        $variantId = $request->input('variant_id');
        $quantity = $request->input('quantity');
        $branchId = $request->input('branch_id');

        // Ambil data variant dan harga
        $variant = ProductVariant::findOrFail($variantId);
        $productId = $variant->product_id;

        // Ambil harga saat ini (price_cents) dari variant
        // Asumsi kolom harga di variant adalah 'price_cents'
        $priceCents = $variant->price;

        try {
            DB::beginTransaction();

            // 2. Cari atau Buat Keranjang (Cart). Unique (customer_id, branch_id) aktif di DB.
            $cart = Carts::firstOrCreate([
                'customer_id' => $customerId,
                'branch_id' => $branchId,
            ]);

            // Kunci baris keranjang: request add-to-cart bersamaan untuk keranjang yang sama diproses berurutan,
            // sehingga baca-ubah-tulis kuantitas di bawah tidak saling menimpa.
            Carts::whereKey($cart->id)->lockForUpdate()->first();

            // 3. Cari atau Update Item Keranjang (CartItem)
            $cartItem = Cart_Items::where('cart_id', $cart->id)
                ->where('variant_id', $variantId)
                ->where('product_id', $productId)
                ->where('deleted_at', null)
                ->first();

            $currentQty = $cartItem ? (int) $cartItem->quantity : 0;
            $newQuantity = $currentQty + $quantity;

            // Stok tersedia (sudah dikurangi reservasi order lain) di cabang ini.
            $available = $this->availableStock((int) $variantId, (int) $branchId);
            if ($newQuantity > $available) {
                DB::rollBack();

                $maxAdd = max(0, (int) floor($available) - $currentQty);
                return response()->json([
                    'success' => false,
                    'message' => $available < 1
                        ? 'Stok produk ini sedang habis di cabang yang dipilih.'
                        : "Stok tersedia {$this->fmtQty($available)}" . ($currentQty > 0 ? ", {$currentQty} sudah ada di keranjang Anda" : '') . '.',
                    'max_stock' => (int) floor($available),
                    'max_add' => $maxAdd,
                ], 422);
            }

            if ($cartItem) {
                // Item sudah ada, update kuantitas dan harga (sebagai snapshot)
                $cartItem->update([
                    'quantity' => $newQuantity,
                    'price_cents' => $priceCents,
                ]);
                $message = 'Kuantitas produk berhasil diperbarui di keranjang.';
            } else {
                $cartItem = Cart_Items::create([
                    'cart_id' => $cart->id,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => $quantity,
                    'price_cents' => $priceCents,
                ]);
                $message = 'Produk berhasil ditambahkan ke keranjang.';
            }

            DB::commit();

            // 4. Berikan Response
            return response()->json([
                'success' => true,
                'message' => $message,
                'cart_count' => $cart->items()->count(), // Jumlah item unik di keranjang
                'total_items_quantity' => $cart->items()->sum('quantity'), // Total kuantitas
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Gagal menambahkan produk ke keranjang.',
            ], 500);
        }
    }

    /** Stok yang masih bisa dipesan (inventory.available = on_hand - reserved) untuk varian di cabang. */
    private function availableStock(int $variantId, int $branchId): float
    {
        return (float) (Inventory::where('variant_id', $variantId)
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at')
            ->value('available') ?? 0);
    }

    private function fmtQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') ?: '0';
    }

    public function destroy($itemId)
    {
        // 1. Cari item keranjang berdasarkan ID
        $item = Cart_Items::find($itemId);

        // 2. Periksa apakah item ditemukan
        if (!$item) {
            return response()->json(['success' => false, 'message' => 'Item keranjang tidak ditemukan.'], 404);
        }


        if ($item->cart->customer_id !== auth()->guard('customer')->user()->id) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Item bukan milik Anda.'], 403);
        }

        // 4. Hapus item dari database
        try {
            $item->delete();

            // 5. Beri respons sukses
            return response()->json([
                'success' => true,
                'message' => 'Produk berhasil dihapus dari keranjang.'
            ], 200);
        } catch (\Exception $e) {
            // Tangani error database atau lainnya
            return response()->json(['success' => false, 'message' => 'Gagal menghapus produk: ' . $e->getMessage()], 500);
        }
    }

    public function updateQuantity(Request $request, $itemId)
    {
        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        try {
            $customerId = Auth::guard('customer')->id();

            $result = DB::transaction(function () use ($request, $itemId, $customerId) {
                // Hanya item milik customer yang login; dikunci agar update bersamaan berurutan.
                $cartItem = Cart_Items::whereKey($itemId)
                    ->whereHas('cart', fn($q) => $q->where('customer_id', $customerId))
                    ->with('cart')
                    ->lockForUpdate()
                    ->first();

                if (!$cartItem) {
                    return ['status' => 404, 'body' => ['success' => false, 'message' => 'Item keranjang tidak ditemukan.']];
                }

                $requested = (int) $request->input('quantity');
                $available = $this->availableStock((int) $cartItem->variant_id, (int) $cartItem->cart->branch_id);
                $max = (int) floor($available);

                if ($requested > $max) {
                    // Simpan jumlah maksimum yang tersedia agar tampilan dan database konsisten.
                    if ($max >= 1) {
                        $cartItem->update(['quantity' => $max]);
                    }

                    return ['status' => 200, 'body' => [
                        'success' => false,
                        'message' => $max < 1
                            ? 'Stok produk ini sedang habis di cabang yang dipilih.'
                            : "Stok tersedia hanya {$this->fmtQty($available)}.",
                    ] + ($max >= 1 ? ['max_stock' => $max] : [])];
                }

                $cartItem->update(['quantity' => $requested]);

                return ['status' => 200, 'body' => [
                    'success' => true,
                    'message' => 'Kuantitas berhasil diperbarui.',
                    'new_quantity' => $cartItem->quantity,
                ]];
            });

            return response()->json($result['body'], $result['status']);
        } catch (\Exception $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Gagal memperbarui kuantitas.'], 500);
        }
    }
}
