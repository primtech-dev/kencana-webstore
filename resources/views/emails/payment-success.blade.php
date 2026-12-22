<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Pembayaran Berhasil</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; background: #f3f4f6; margin: 0; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border-radius: 8px; padding: 24px;">
        <h2 style="margin-top: 0;">Pembayaran Berhasil</h2>
        <p>Halo {{ $order->customer->full_name ?? 'Pelanggan' }},</p>
        <p>Pembayaran untuk pesanan <strong>{{ $order->order_no }}</strong> telah kami terima. Terima kasih telah berbelanja di Kencana Store.</p>

        <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
            @foreach ($order->items as $item)
                <tr>
                    <td style="padding: 6px 0;">{{ $item->product_name }} &times; {{ $item->line_quantity }}</td>
                    <td style="padding: 6px 0; text-align: right;">Rp{{ number_format($item->line_total, 0, ',', '.') }}</td>
                </tr>
            @endforeach
            <tr>
                <td style="padding: 6px 0;">Ongkos Kirim</td>
                <td style="padding: 6px 0; text-align: right;">Rp{{ number_format($order->shipping_cost ?? 0, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td style="padding: 10px 0; border-top: 1px solid #e5e7eb;"><strong>Total Dibayar</strong></td>
                <td style="padding: 10px 0; border-top: 1px solid #e5e7eb; text-align: right;"><strong>Rp{{ number_format($order->total_amount, 0, ',', '.') }}</strong></td>
            </tr>
        </table>

        <p style="font-size: 14px;">
            Cabang: {{ $order->branch->name ?? '-' }}<br>
            Metode pembayaran: {{ $paymentType }}
        </p>

        <p>
            <a href="{{ route('history.transactions.show', $order->order_no) }}"
               style="display: inline-block; background: #f97316; color: #ffffff; padding: 10px 18px; border-radius: 6px; text-decoration: none;">Lihat Detail Pesanan</a>
        </p>
        <p style="font-size: 12px; color: #6b7280;">Pesanan Anda akan segera diproses oleh toko.</p>
    </div>
</body>
</html>
