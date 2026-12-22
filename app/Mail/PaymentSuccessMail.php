<?php

namespace App\Mail;

use App\Models\Order;
use App\Services\MidtransService;
use App\Support\OrderPresenter;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PaymentSuccessMail extends Mailable
{
    public function __construct(public Order $order)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pembayaran Berhasil - Pesanan ' . $this->order->order_no);
    }

    public function content(): Content
    {
        $meta = app(MidtransService::class)->metaOf($this->order);

        return new Content(
            view: 'emails.payment-success',
            with: ['paymentType' => OrderPresenter::paymentType($meta['midtrans']['payment_type'] ?? null) ?? 'Midtrans'],
        );
    }
}
