<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\AdminAlertNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Helpers\ImageHelper;
use App\Models\Voucher;

class RegistrationController extends Controller
{
    public function myRegistrations()
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Silakan login terlebih dahulu.'], 401);
        }

        $registrations = Registration::with('event')->where('user_id', $user->id)->latest()->get();

        // Samakan aturan akses dengan halaman Event Saya: link Zoom/sertifikat/rekaman
        // hanya untuk pendaftaran yang sudah diverifikasi dan tier-nya berhak.
        $registrations->each(function (Registration $reg) {
            $reg->certificate_status = \App\Services\CertificateService::eventStatus($reg);
            $event = $reg->event;
            if (!$event) return;
            $premium = in_array($reg->tier, ['premium', 'vip'], true);
            if ($reg->status !== 'verified') {
                $event->join_link = null;
                $event->join_instructions = null;
                $event->certificate_link = null;
                $event->recording_link = null;
            } else {
                if ($event->certificate_tier === 'premium' && !$premium) $event->certificate_link = null;
                if ($event->recording_tier === 'premium' && !$premium) $event->recording_link = null;
            }
        });

        return response()->json(['success' => true, 'data' => $registrations]);
    }

    public function store(Request $request)
    {
        $user = auth()->user(); 
        if (!$user) {
            return response()->json([
                'success' => false, 
                'message' => 'Akses ditolak. Sesi Anda tidak valid atau belum login.'
            ], 401);
        }

        $request->validate([
            'event_id'      => 'required|exists:events,id',
            'tier'          => 'required|in:free,premium',
            'payment_proof' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'voucher_code'  => 'nullable|string'
        ]);

        $event = Event::findOrFail($request->event_id);

        if ($event->end_time < now()) {
            return response()->json(['success' => false, 'message' => 'Pendaftaran gagal. Kelas ini telah berakhir.'], 400);
        }

        $existing = Registration::where('user_id', $user->id)->where('event_id', $event->id)->first();
        if ($existing) {
            return response()->json([
                'success' => false, 
                'message' => 'Anda sudah terdaftar di kelas ini dengan tiket ' . strtoupper($existing->tier) . '. Anda tidak dapat mendaftar lagi atau mengubah kategori tiket.'
            ], 400); 
        }

        $currentParticipants = Registration::where('event_id', $event->id)
                                           ->whereIn('status', ['verified', 'pending'])
                                           ->count();
                                           
        if ($currentParticipants >= $event->quota && $event->quota > 0) {
            return response()->json(['success' => false, 'message' => 'Maaf, kuota untuk kelas ini sudah penuh!'], 400);
        }

        $priceToPay = $request->tier === 'premium' ? ($event->premium_price ?? $event->basic_price) : $event->basic_price;
        $priceToPay = (int) $priceToPay;

        $voucherCode    = null;
        $discountAmount = 0;

        if ($request->filled('voucher_code') && $priceToPay > 0) {
            $voucherInput = strtoupper(trim($request->voucher_code));
            $cleanInput   = str_replace(' ', '', $voucherInput);
            $voucher      = Voucher::where('code', $voucherInput)
                ->orWhereRaw("REPLACE(code, ' ', '') = ?", [$cleanInput])
                ->first();

            if (!$voucher || !$voucher->isValid()) {
                return response()->json(['success' => false, 'message' => 'Kode voucher tidak valid atau sudah tidak berlaku.'], 422);
            }

            if ($voucher->applicable_to !== 'all' && $voucher->applicable_to !== 'event') {
                return response()->json(['success' => false, 'message' => 'Voucher ini tidak berlaku untuk Event / Program.'], 422);
            }

            if ($priceToPay < $voucher->min_purchase) {
                return response()->json(['success' => false, 'message' => 'Total pembelian tidak memenuhi minimum penggunaan voucher.'], 422);
            }

            $discountAmount = $voucher->calculateDiscount($priceToPay);
            $priceToPay     = max(0, $priceToPay - $discountAmount);
            $voucherCode    = $voucher->code;
            $voucher->increment('used_count');
        }
        
        // 🔥 LOGIKA PERBAIKAN: Default status jika Rp 0
        $status = 'verified'; 
        $returnMessage = 'Pendaftaran kelas gratis berhasil diselesaikan!';
        $paymentPath = null;

        // 🔥 LOGIKA JIKA BERBAYAR (> 0)
        if ($priceToPay > 0) {
            if (!$request->hasFile('payment_proof')) {
                return response()->json([
                    'success' => false, 
                    'message' => 'Pendaftaran gagal. Bukti pembayaran wajib diunggah karena kelas ini berbayar.'
                ], 400);
            }
            
            $paymentPath = ImageHelper::compressAndStore($request->file('payment_proof'), 'payments', 1200, 1600, 80);
            $status = 'verified'; // 🔥 AUTO-APPROVE: Langsung verified, Admin cek mutasi belakangan
            $returnMessage = 'Pembayaran berhasil! Akses Anda telah aktif. Selamat mengikuti kelas!';
        }

        $eventPrefix = str_pad($event->id, 3, '0', STR_PAD_LEFT);
        $ticketCode = "AM-". date('Y') . "-{$eventPrefix}-" . strtoupper(Str::random(5)); // AM untuk Amania

        $registration = Registration::create([
            'ticket_code'     => $ticketCode,
            'user_id'         => $user->id,
            'event_id'        => $event->id,
            'name'            => $user->name,
            'email'           => $user->email,
            'payment_proof'   => $paymentPath,
            'status'          => $status, // Akan masuk 'verified' otomatis jika Rp 0
            'tier'            => $request->tier,
            'total_amount'    => $priceToPay,
            'voucher_code'    => $voucherCode,
            'discount_amount' => $discountAmount,
        ]);

        \App\Services\AdminTransactionNotifier::send([
            'type'           => $priceToPay > 0 ? 'Pendaftaran Event (Berbayar)' : 'Pendaftaran Event (Gratis)',
            'reference'      => $ticketCode,
            'customer_name'  => $user->name,
            'customer_email' => $user->email,
            'items'          => [['name' => $event->title . ' · Tiket ' . ($request->tier === 'premium' ? 'Premium' : 'Basic'), 'price' => $priceToPay + $discountAmount]],
            'amount'         => $priceToPay,
            'discount'       => $discountAmount,
            'voucher'        => $voucherCode,
            'method'         => $priceToPay > 0 ? 'QRIS (bukti diunggah)' : 'Gratis',
            'status'         => 'Terverifikasi otomatis',
            'proof_path'     => $paymentPath,
            'admin_url'      => '/admin/registrations',
        ]);

        // 🔥 TRIGGER NOTIFIKASI KE ADMIN 🔥
        $admins = User::where('role', 'admin')->get();
        if ($admins->count() > 0) {
            Notification::send($admins, new AdminAlertNotification([
                'title' => 'Pendaftaran Baru',
                'message' => "{$user->name} mendaftar di program {$event->title}.",
                'status' => $status,
                'url' => '/admin/registrations'
            ]));
        }

        return response()->json([
            'success' => true,
            'message' => $returnMessage,
            'data'    => $registration
        ], 201);
    }

    public function reuploadProof(Request $request, $id)
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Silakan login terlebih dahulu.'], 401);
        }

        $request->validate([
            'payment_proof' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120'
        ]);
        
        $registration = Registration::where('id', $id)->where('user_id', $user->id)->firstOrFail();

        if ($registration->status !== 'rejected') {
            return response()->json([
                'success' => false, 
                'message' => 'Hanya pendaftaran yang ditolak yang dapat mengunggah ulang bukti.'
            ], 400);
        }

        $paymentPath = ImageHelper::compressAndStore($request->file('payment_proof'), 'payments', 1200, 1600, 80);

        $registration->update([
            'payment_proof' => $paymentPath,
            'status' => 'verified', // 🔥 AUTO-APPROVE: Langsung verified
            'rejection_reason' => null
        ]);

        $registration->loadMissing('event');
        \App\Services\AdminTransactionNotifier::send([
            'type'           => 'Unggah Ulang Bukti Bayar Event',
            'reference'      => $registration->ticket_code,
            'customer_name'  => $user->name,
            'customer_email' => $user->email,
            'items'          => [['name' => ($registration->event->title ?? 'Event') . ' · Tiket ' . (in_array($registration->tier, ['premium', 'vip']) ? 'Premium' : 'Basic'), 'price' => (int) $registration->total_amount]],
            'amount'         => $registration->total_amount,
            'discount'       => $registration->discount_amount ?? 0,
            'voucher'        => $registration->voucher_code,
            'method'         => 'QRIS (bukti diunggah ulang)',
            'status'         => 'Terverifikasi otomatis',
            'proof_path'     => $paymentPath,
            'admin_url'      => '/admin/registrations',
        ]);

        $admins = User::where('role', 'admin')->get();
        if ($admins->count() > 0) {
            Notification::send($admins, new AdminAlertNotification([
                'title' => 'Upload Bukti Baru',
                'message' => "{$user->name} mengunggah ulang bukti pembayaran.",
                'status' => 'pending',
                'url' => '/admin/registrations'
            ]));
        }

        return response()->json([
            'success' => true,
            'message' => 'Bukti berhasil diunggah ulang! Akses Anda telah aktif kembali.',
            'data' => $registration
        ]);
    }
}