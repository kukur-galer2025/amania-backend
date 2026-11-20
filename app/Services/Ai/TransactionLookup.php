<?php

namespace App\Services\Ai;

use App\Models\CourseEnrollment;
use App\Models\EProductPurchase;
use App\Models\Event;
use App\Models\Registration;

/**
 * Data transaksional per-user (tiket, invoice kursus, invoice e-product).
 *
 * SECURITY: semua pencarian WAJIB difilter user_id; kode milik orang lain tidak pernah dikembalikan.
 */
class TransactionLookup
{
    public function __construct(private PromptGuard $guard)
    {
    }

    /** Netralkan teks yang akan masuk ke prompt (nama/email/judul bisa diisi pihak luar). */
    private function s(?string $v, int $max = 200): string
    {
        return $this->guard->sanitize($v, $max);
    }

    /**
     * Ekstraksi kode tiket event atau nomor invoice transaksi dari query pengguna.
     *
     * SECURITY: Setiap data transaksi yang ditemukan WAJIB divalidasi kepemilikannya:
     * - Jika user LOGIN  → hanya tampilkan transaksi milik user tersebut (filter user_id).
     * - Jika user GUEST  → blokir akses ke detail spesifik transaksi (set ke null).
     *
     * Ini mencegah user A membaca data transaksi user B hanya dengan
     * mengetikkan kode tiket/invoice orang lain di chatbot.
     */
    public function extract(string $message, $user = null): array
    {
        $result = [
            'ticket'            => null,
            'course_enrollment' => null,
            'eproduct_purchase' => null,
        ];

        // ── SECURITY GATE ──────────────────────────────────────────────────────
        // Jika user TIDAK login (guest), jangan izinkan pelacakan transaksi
        // spesifik via kode/invoice. Kembalikan null semua agar chatbot
        // mengarahkan user untuk login terlebih dahulu.
        // ──────────────────────────────────────────────────────────────────────
        if (!$user) {
            return $result; // Guest: tidak ada data transaksi yang dikembalikan
        }

        $userId = $user->id;

        // 1. Deteksi Ticket Code (misal TK-NATION-007)
        if (preg_match('/TK-[A-Z0-9-]+/i', $message, $m)) {
            $ticketCode = strtoupper($m[0]);
            // SECURITY: Tambahkan filter user_id — hanya tiket milik user sendiri
            $result['ticket'] = Registration::with('event')
                ->where('ticket_code', $ticketCode)
                ->where('user_id', $userId)
                ->first();
        }

        // 2. Deteksi Invoice Kursus (INV-CRS-...)
        if (preg_match('/INV-CRS-[A-Z0-9-]+/i', $message, $m)) {
            $ref = strtoupper($m[0]);
            // SECURITY: Filter user_id
            $result['course_enrollment'] = CourseEnrollment::with('course', 'user')
                ->where('reference', $ref)
                ->where('user_id', $userId)
                ->first();
        }

        // 3. Deteksi Invoice E-Product (INV-EP-...)
        if (preg_match('/INV-EP-[A-Z0-9-]+/i', $message, $m)) {
            $ref = strtoupper($m[0]);
            // SECURITY: Filter user_id
            $result['eproduct_purchase'] = EProductPurchase::with(['items.eProduct', 'buyer'])
                ->where('reference', $ref)
                ->where('user_id', $userId)
                ->first();
        }

        // 4. Deteksi Invoice umum jika diawali INV- (bukan INV-CRS- atau INV-EP-)
        if (preg_match('/INV-[A-Z0-9-]+/i', $message, $m)) {
            $ref = strtoupper($m[0]);
            if (!$result['course_enrollment']) {
                // SECURITY: Filter user_id
                $result['course_enrollment'] = CourseEnrollment::with('course', 'user')
                    ->where('reference', $ref)
                    ->where('user_id', $userId)
                    ->first();
            }
            if (!$result['eproduct_purchase']) {
                // SECURITY: Filter user_id
                $result['eproduct_purchase'] = EProductPurchase::with(['items.eProduct', 'buyer'])
                    ->where('reference', $ref)
                    ->where('user_id', $userId)
                    ->first();
            }
        }

        return $result;
    }

    // ─────────────────────────────────────────────────────────
    // JALUR 2: MULTI-DOMAIN DYNAMIC TRANSACTIONAL CONTEXT
    // ─────────────────────────────────────────────────────────
    public function buildContext($user, array $queriedData): string
    {
        $ctx = '';

        // 1. Data Hasil Query Spesifik (Tiket atau Invoice)
        if (!empty($queriedData['ticket'])) {
            $reg = $queriedData['ticket'];
            $ev = $reg->event;
            $ctx .= "=== DATA TRANSAKSI TIKET SPESIFIK (HASIL QUERY USER) ===\n";
            $ctx .= "Kode Tiket: {$reg->ticket_code}\n";
            $ctx .= "Peserta: " . $this->s($reg->name, 100) . " (" . $this->s($reg->email, 100) . ")\n";
            $ctx .= "Acara: " . $this->s($ev ? $ev->title : 'Webinar') . "\n";
            $ctx .= "Status Tiket: {$reg->status}\n";
            $ctx .= "Tier: " . strtoupper($reg->tier ?? 'free') . "\n";
            if ($reg->rejection_reason) {
                $ctx .= "Alasan Penolakan: " . $this->s($reg->rejection_reason, 300) . "\n";
            }
            $ctx .= "\n";
        }

        if (!empty($queriedData['course_enrollment'])) {
            $enr = $queriedData['course_enrollment'];
            $crs = $enr->course;
            $ctx .= "=== DATA TRANSAKSI KURSUS SPESIFIK (HASIL QUERY USER) ===\n";
            $ctx .= "No. Invoice: {$enr->reference}\n";
            $ctx .= "Kursus: " . $this->s($crs ? $crs->title : 'N/A') . "\n";
            $ctx .= "Total: Rp " . number_format($enr->amount, 0, ',', '.') . "\n";
            $ctx .= "Status: {$enr->status}\n\n";
        }

        if (!empty($queriedData['eproduct_purchase'])) {
            $pur = $queriedData['eproduct_purchase'];
            $itemsStr = $this->s($pur->items->map(fn($it) => $it->eProduct?->title ?? 'Modul')->implode(', '), 300);
            $ctx .= "=== DATA TRANSAKSI E-PRODUCT SPESIFIK (HASIL QUERY USER) ===\n";
            $ctx .= "No. Invoice: {$pur->reference}\n";
            $ctx .= "Produk: {$itemsStr}\n";
            $ctx .= "Total: Rp " . number_format($pur->amount, 0, ',', '.') . "\n";
            $ctx .= "Status: {$pur->status}\n\n";
        }

        // 2. Data Transaksional Pengguna Aktif (User Login)
        if ($user) {
            $ctx .= "=== DATA TRANSAKSIONAL MULTI-LAYANAN USER AKTIF ===\n";
            $ctx .= "User: " . $this->s($user->name, 100) . " | Email: " . $this->s($user->email, 100) . "\n";

            // Tiket Event
            $regs = Registration::where('user_id', $user->id)->with('event')->get();
            if ($regs->isNotEmpty()) {
                $ctx .= "Daftar Tiket Webinar User:\n";
                foreach ($regs as $r) {
                    $evTitle = $this->s($r->event ? $r->event->title : 'Webinar');
                    $ctx .= "- Tiket: {$r->ticket_code} | Acara: {$evTitle} | Status: {$r->status} | Tier: {$r->tier}\n";
                }
            }

            // Kursus
            $enrollments = CourseEnrollment::where('user_id', $user->id)->with('course')->get();
            if ($enrollments->isNotEmpty()) {
                $ctx .= "Daftar Enrollment Kursus User:\n";
                foreach ($enrollments as $e) {
                    $crTitle = $this->s($e->course ? $e->course->title : 'Kursus');
                    $ctx .= "- Ref: {$e->reference} | Kursus: {$crTitle} | Status: {$e->status}\n";
                }
            }

            // E-Product
            $purchases = EProductPurchase::where('user_id', $user->id)->with('items.eProduct')->get();
            if ($purchases->isNotEmpty()) {
                $ctx .= "Daftar Pembelian E-Product User:\n";
                foreach ($purchases as $p) {
                    $itemsStr = $this->s($p->items->map(fn($it) => $it->eProduct?->title ?? 'Modul')->implode(', '), 300);
                    $ctx .= "- Invoice: {$p->reference} | Produk: {$itemsStr} | Status: {$p->status}\n";
                }
            }
            $ctx .= "\n";
        }

        return $ctx;
    }
}
