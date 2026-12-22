<?php

namespace App\Services;

use App\Mail\AdminTransactionMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Kirim email ke admin untuk setiap transaksi (event, e-produk, kursus).
 *
 * Email dikirim setelah respons ke pembeli selesai, jadi checkout tidak ikut
 * melambat, dan kegagalan kirim email tidak pernah menggagalkan transaksi.
 */
class AdminTransactionNotifier
{
    /**
     * @param array{type:string,reference:string,customer_name:string,customer_email:string,items:array,amount:int|float,
     *              discount?:int|float,voucher?:?string,method?:?string,status?:?string,proof_path?:?string,admin_url?:?string} $tx
     */
    public static function send(array $tx): void
    {
        $to = config('mail.admin_notify.to', []);
        if (empty($to)) return;

        $tx += ['discount' => 0, 'voucher' => null, 'method' => null, 'status' => null, 'proof_path' => null, 'admin_url' => null];
        $tx['amount'] = (int) $tx['amount'];
        $tx['discount'] = (int) $tx['discount'];
        $tx['time'] = now()->timezone('Asia/Jakarta')->locale('id')->translatedFormat('l, j F Y · H:i') . ' WIB';
        $tx['proof_url'] = $tx['proof_path'] ? Storage::disk('public')->url($tx['proof_path']) : null;
        $tx['admin_link'] = $tx['admin_url'] ? rtrim(env('FRONTEND_URL', 'https://amania.id'), '/') . $tx['admin_url'] : null;

        $deliver = function () use ($to, $tx) {
            try {
                $mailer = config('mail.mailers.admin.username') ? 'admin' : config('mail.default');
                $mail = new AdminTransactionMail($tx);
                if ($from = config('mail.admin_notify.from')) {
                    $mail->from($from, 'Amania · Transaksi');
                }
                Mail::mailer($mailer)->to($to)->send($mail);
            } catch (\Throwable $e) {
                Log::warning('Email transaksi ke admin gagal (' . $tx['reference'] . '): ' . $e->getMessage());
            }
        };

        app()->runningInConsole() ? $deliver() : dispatch($deliver)->afterResponse();
    }
}
