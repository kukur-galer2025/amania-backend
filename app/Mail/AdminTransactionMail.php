<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;

/** Email ringkasan satu transaksi untuk admin. */
class AdminTransactionMail extends Mailable
{
    use Queueable;

    public function __construct(public array $tx)
    {
    }

    public function envelope(): Envelope
    {
        $amount = $this->tx['amount'] > 0 ? 'Rp' . number_format($this->tx['amount'], 0, ',', '.') : 'Gratis';
        return new Envelope(
            subject: "[Amania] {$this->tx['type']} · {$amount} · {$this->tx['customer_name']}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-transaction', with: ['tx' => $this->tx]);
    }

    public function attachments(): array
    {
        $proof = $this->tx['proof_path'] ?? null;
        if ($proof && Storage::disk('public')->exists($proof)) {
            return [Attachment::fromStorageDisk('public', $proof)->as('bukti-bayar-' . $this->tx['reference'] . '.' . pathinfo($proof, PATHINFO_EXTENSION))];
        }
        return [];
    }
}
