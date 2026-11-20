<?php

namespace App\Services\Ai;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\EProduct;
use App\Models\EProductPurchase;
use App\Models\Event;
use App\Models\Registration;

/**
 * Mesin fallback lokal (Local Hybrid RAG): router intent berbasis aturan + data realtime dari database.
 * Dipakai saat Gemini tidak tersedia, sehingga chatbot tetap menjawab (zero-downtime).
 */
class LocalIntentEngine
{
    public function __construct(private AssistantSettings $settings)
    {
    }

    /**
     * Local Hybrid RAG Engine
     * Mengimplementasikan Rule Intent Router dan Fallback Customer Service secara presisi
     */
    /**
     * Cocokkan kata/frasa pada teks dengan batas kata di AWAL (mencegah "seven" cocok dengan "event").
     * $wholeWord = true juga memberi batas di AKHIR (untuk kata pendek seperti "cs" agar tidak cocok dengan "topics").
     * Imbuhan di akhir kata tetap boleh bila $wholeWord = false ("kursusnya", "webinar-nya").
     */
    private function hasTerm(string $q, array $terms, bool $wholeWord = false): bool
    {
        foreach ($terms as $term) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . ($wholeWord ? '(?![\p{L}\p{N}])' : '') . '/u';
            if (preg_match($pattern, $q)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Jawaban jujur saat data tidak dapat diperiksa karena gangguan sementara (bukan "tidak ditemukan").
     *
     * @return string[]
     */
    public function unavailable(string $what): array
    {
        $card = json_encode([
            'type'     => 'cs',
            'title'    => 'Hubungi Customer Service Amania',
            'subtitle' => 'Bantuan langsung oleh Tim Support',
            'badge'    => ['label' => 'CS Online', 'color' => 'green'],
            'detail'   => 'WhatsApp: ' . $this->settings->csPhone(),
            'link'     => $this->settings->csWaUrl(),
            'icon'     => 'headset',
        ]);

        return [
            "### ⚠️ Pengecekan Sementara Tidak Tersedia\n\n",
            "Maaf, sistem sedang mengalami gangguan sementara sehingga saya **tidak dapat memeriksa {$what}** saat ini. Ini **bukan** berarti datanya tidak ada.\n\n",
            "Silakan coba lagi beberapa saat lagi, atau hubungi Customer Service jika Anda membutuhkan bantuan segera.\n\n",
            "[CARD:{$card}]\n",
        ];
    }

    public function respond(string $query, $user, array $queriedData, array $degraded = []): array
    {
        $q = mb_strtolower($query);
        $responseChunks = [];

        // ── Klasifikasi intent (batas kata, bukan sekadar substring) ──
        $topicEvent    = $this->hasTerm($q, ['webinar', 'event', 'seminar', 'acara', 'workshop', 'kuota', 'jadwal']);
        $topicEproduct = $this->hasTerm($q, ['e-product', 'eproduct', 'e product', 'modul', 'ebook', 'e-book', 'e book', 'template', 'buku']);
        $topicCourse   = $this->hasTerm($q, ['kursus', 'course', 'kelas', 'pelatihan', 'belajar', 'materi kelas', 'sertifikat kelulusan']);
        $topicPayment  = $this->hasTerm($q, ['cara daftar', 'cara bayar', 'qris', 'transfer', 'pembayaran']);
        $anyTopic      = $topicEvent || $topicEproduct || $topicCourse || $topicPayment;

        // Kata KUAT = pasti butuh manusia → selalu eskalasi ke CS.
        // Kata LEMAH ("masalah", "error", ...) sering muncul di pertanyaan biasa ("kursus untuk masalah database"),
        // jadi hanya dianggap eskalasi bila tidak ada topik layanan yang jelas.
        $strongCs = $this->hasTerm($q, ['customer service', 'komplain', 'sengketa', 'salah transfer', 'gagal bayar', 'lupa password',
                                        'refund', 'pengembalian dana', 'kerja sama', 'kerjasama', 'instruktur'])
                 || $this->hasTerm($q, ['cs', 'admin', 'b2b'], true);
        $weakCs   = $this->hasTerm($q, ['bantuan', 'kendala', 'masalah', 'error']);

        $asksOwnTransactions = $this->hasTerm($q, ['tiket saya', 'transaksi saya', 'status tiket', 'status pendaftaran', 'pesanan saya']);

        $hasTicketMatch = !empty($queriedData['ticket']);
        $hasCourseMatch = !empty($queriedData['course_enrollment']);
        $hasEproductMatch = !empty($queriedData['eproduct_purchase']);

        // Deteksi pola kode tiket (TK-...) atau invoice (INV-...) pada pesan pengguna
        $hasTicketPattern = (bool) preg_match('/TK-[A-Z0-9-]+/i', $query, $ticketMatches);
        $hasInvoicePattern = (bool) preg_match('/INV-[A-Z0-9-]+/i', $query, $invoiceMatches);
        $detectedEntityCode = $ticketMatches[0] ?? ($invoiceMatches[0] ?? null);

        // Gangguan sementara: jujur, jangan mengaku "tidak ditemukan" / "belum ada riwayat" padahal datanya tidak bisa dicek.
        if ($user && !empty($degraded['lookup']) && ($hasTicketPattern || $hasInvoicePattern || $asksOwnTransactions)) {
            return $this->unavailable('data tiket dan transaksi Anda');
        }
        if (!empty($degraded['catalog']) && ($topicEvent || $topicEproduct || $topicCourse)) {
            return $this->unavailable('katalog webinar, e-product, dan kursus');
        }

        // ── INTENT 1A: GUEST MENANYAKAN TIKET ATAU INVOICE SPESIFIK (SECURITY GUARD) ──
        if (!$user && ($hasTicketPattern || $hasInvoicePattern)) {
            $entityType = $hasTicketPattern ? 'Tiket Acara / Webinar' : 'Invoice Transaksi';
            $codeStr = $detectedEntityCode ? strtoupper($detectedEntityCode) : 'transaksi Anda';

            $responseChunks[] = "### 🔒 Verifikasi Keamanan Diperlukan\n\n";
            $responseChunks[] = "Demi melindungi **privasi dan keamanan data pengguna Platform Amania**, rincian mengenai {$entityType} (`{$codeStr}`) hanya dapat diakses oleh pemilik akun yang bersangkutan.\n\n";
            $responseChunks[] = "Silakan **[Masuk / Login ke Akun Anda](/login)** terlebih dahulu untuk memeriksa status pendaftaran, tautan akses webinar, atau detail pembayaran Anda.\n\n";
            $responseChunks[] = "💡 *Belum memiliki akun Amania?* Silakan mendaftar di halaman **[Registrasi Akun](/register)**, atau hubungi [Customer Service via WhatsApp](" . $this->settings->csWaUrl() . ") jika membutuhkan bantuan lebih lanjut.\n\n";

            $authCard = json_encode([
                'type'     => 'ticket',
                'title'    => 'Silakan Login untuk Cek Tiket',
                'subtitle' => "Kode: {$codeStr}",
                'badge'    => ['label' => 'Login Diperlukan', 'color' => 'yellow'],
                'detail'   => 'Klik untuk menuju halaman Login',
                'link'     => '/login',
                'icon'     => 'alert',
            ]);
            $responseChunks[] = "[CARD:{$authCard}]\n";
        }
        // ── INTENT 1B: PENCARIAN TRANSAKSI / TIKET / INVOICE MILIK USER LOGIN ──
        elseif ($hasTicketMatch || $hasCourseMatch || $hasEproductMatch) {
            $responseChunks[] = "### 🔍 Hasil Pelacakan Data Transaksional Terpadu:\n\n";

            if ($hasTicketMatch) {
                $reg = $queriedData['ticket'];
                $ev = $reg->event;
                $statusLabel = match ($reg->status) {
                    'verified' => '✅ TERVERIFIKASI (Tiket Aktif)',
                    'pending'  => '⏳ MENUNGGU VERIFIKASI ADMIN',
                    'rejected' => '❌ DITOLAK (Perlu Upload Ulang Bukti)',
                    default    => strtoupper($reg->status),
                };
                $badgeColor = $reg->status === 'verified' ? 'green' : ($reg->status === 'pending' ? 'yellow' : 'red');

                $responseChunks[] = "🎟️ **Layanan Webinar / Acara Digital**:\n";
                $responseChunks[] = "- **Kode Tiket**: `{$reg->ticket_code}`\n";
                $responseChunks[] = "- **Nama Acara**: " . ($ev ? $ev->title : 'Webinar Amania') . "\n";
                $responseChunks[] = "- **Nama Peserta**: {$reg->name} ({$reg->email})\n";
                $responseChunks[] = "- **Tier Tiket**: " . strtoupper($reg->tier ?? 'free') . "\n";
                $responseChunks[] = "- **Status Saat Ini**: **{$statusLabel}**\n";

                if ($reg->status === 'verified' && $ev && $ev->join_link) {
                    $responseChunks[] = "- **Link Akses Acara**: [Masuk ke Sesi Live]({$ev->join_link})\n";
                } elseif ($reg->status === 'rejected') {
                    $responseChunks[] = "- **Alasan Penolakan**: " . ($reg->rejection_reason ?: 'Bukti transfer tidak jelas/buram.') . "\n";
                    $responseChunks[] = "  *Silakan upload ulang bukti pembayaran di menu Tiket Aktif atau hubungi Customer Service jika ada kendala.*\n";
                }

                $card = json_encode([
                    'type'     => 'ticket',
                    'title'    => $reg->ticket_code,
                    'subtitle' => $ev ? $ev->title : 'Tiket Acara',
                    'badge'    => ['label' => strtoupper($reg->status), 'color' => $badgeColor],
                    'detail'   => 'Status: ' . $statusLabel,
                    'link'     => '/events',
                    'icon'     => $reg->status === 'verified' ? 'check' : ($reg->status === 'pending' ? 'clock' : 'alert'),
                ]);
                $responseChunks[] = "\n[CARD:{$card}]\n\n";
            }

            if ($hasCourseMatch) {
                $enr = $queriedData['course_enrollment'];
                $crs = $enr->course;
                $statusLabel = match ($enr->status) {
                    'PAID'     => '✅ LUNAS (Akses Materi Terbuka)',
                    'UNPAID'   => '⏳ BELUM DIBAYAR (Menunggu Pembayaran)',
                    'EXPIRED'  => '⚠️ KADALUARSA',
                    default    => strtoupper($enr->status),
                };
                $color = $enr->status === 'PAID' ? 'green' : 'yellow';

                $responseChunks[] = "🎓 **Layanan Kursus Online (E-Learning)**:\n";
                $responseChunks[] = "- **No. Invoice**: `{$enr->reference}`\n";
                $responseChunks[] = "- **Kursus**: " . ($crs ? $crs->title : 'Kursus Amania') . "\n";
                $responseChunks[] = "- **Total Biaya**: Rp " . number_format($enr->amount, 0, ',', '.') . "\n";
                $responseChunks[] = "- **Status Pembayaran**: **{$statusLabel}**\n";

                $card = json_encode([
                    'type'     => 'course',
                    'title'    => $enr->reference,
                    'subtitle' => $crs ? $crs->title : 'Kursus',
                    'badge'    => ['label' => strtoupper($enr->status), 'color' => $color],
                    'detail'   => 'Kelas: ' . ($crs ? $crs->title : '-'),
                    'link'     => $crs ? "/courses/{$crs->slug}" : '/courses',
                    'icon'     => 'course',
                ]);
                $responseChunks[] = "\n[CARD:{$card}]\n\n";
            }

            if ($hasEproductMatch) {
                $pur = $queriedData['eproduct_purchase'];
                $statusLabel = match ($pur->status) {
                    'PAID'     => '✅ LUNAS (File Materi Siap Diunduh)',
                    'UNPAID'   => '⏳ BELUM DIBAYAR',
                    default    => strtoupper($pur->status),
                };
                $color = $pur->status === 'PAID' ? 'green' : 'yellow';

                $itemNames = $pur->items->map(fn($i) => $i->eProduct?->title ?? 'Modul E-Product')->implode(', ');

                $responseChunks[] = "📦 **Layanan Modul E-Product Premium**:\n";
                $responseChunks[] = "- **No. Invoice**: `{$pur->reference}`\n";
                $responseChunks[] = "- **Produk Digital**: {$itemNames}\n";
                $responseChunks[] = "- **Total Nominal**: Rp " . number_format($pur->amount, 0, ',', '.') . "\n";
                $responseChunks[] = "- **Status Transaksi**: **{$statusLabel}**\n";

                $card = json_encode([
                    'type'     => 'eproduct',
                    'title'    => $pur->reference,
                    'subtitle' => $itemNames,
                    'badge'    => ['label' => strtoupper($pur->status), 'color' => $color],
                    'detail'   => 'Status: ' . $statusLabel,
                    'link'     => '/e-products',
                    'icon'     => 'package',
                ]);
                $responseChunks[] = "\n[CARD:{$card}]\n\n";
            }
        }
        // ── INTENT 1C: USER LOGIN MENGETIK KODE TIKET / INVOICE TAPI TIDAK DITEMUKAN DI AKUNNYA ──
        elseif ($user && ($hasTicketPattern || $hasInvoicePattern)) {
            $codeStr = $detectedEntityCode ? strtoupper($detectedEntityCode) : 'yang Anda cari';
            $responseChunks[] = "### ⚠️ Transaksi Tidak Ditemukan di Akun Anda\n\n";
            $responseChunks[] = "Halo **{$user->name}**, sistem tidak menemukan data tiket atau invoice dengan kode `{$codeStr}` pada akun Anda saat ini.\n\n";
            $responseChunks[] = "Kemungkinan penyebab:\n";
            $responseChunks[] = "1. Terdapat salah ketik pada kode tiket / nomor invoice.\n";
            $responseChunks[] = "2. Anda terdaftar menggunakan akun atau alamat email yang berbeda saat memesan.\n\n";
            $responseChunks[] = "Silakan periksa kembali kode Anda, atau hubungi [Customer Service Resmi via WhatsApp](" . $this->settings->csWaUrl() . ") jika memerlukan bantuan verifikasi manual.\n";
        }
        // ── INTENT 2: CEK STATUS TRANSAKSI / TIKET SAYA (USER LOGIN / GUEST) ──
        elseif ($asksOwnTransactions) {
            if ($user) {
                $responseChunks[] = "Halo **{$user->name}**! Berikut ringkasan **data transaksional terpadu** di akun Anda:\n\n";

                // 1. Registrasi Webinar
                $regs = Registration::where('user_id', $user->id)->with('event')->orderBy('created_at', 'desc')->get();
                if ($regs->isNotEmpty()) {
                    $responseChunks[] = "🎟️ **Webinar & Seminar Daring**:\n";
                    foreach ($regs as $r) {
                        $st = match ($r->status) {
                            'verified' => '✅ Aktif',
                            'pending'  => '⏳ Verifikasi',
                            'rejected' => '❌ Ditolak',
                            default    => $r->status,
                        };
                        $evTitle = $r->event ? $r->event->title : 'Event';
                        $responseChunks[] = "• **{$evTitle}**\n  Kode: `{$r->ticket_code}` | Tier: " . strtoupper($r->tier ?? 'free') . " | Status: **{$st}**\n";
                    }
                    $responseChunks[] = "\n";
                }

                // 2. Kursus Online
                $enrs = CourseEnrollment::where('user_id', $user->id)->with('course')->orderBy('created_at', 'desc')->get();
                if ($enrs->isNotEmpty()) {
                    $responseChunks[] = "🎓 **Kursus Online Pelatihan**:\n";
                    foreach ($enrs as $e) {
                        $st = $e->status === 'PAID' ? '✅ Terdaftar (Lunas)' : '⏳ Belum Dibayar';
                        $crTitle = $e->course ? $e->course->title : 'Kursus';
                        $responseChunks[] = "• **{$crTitle}**\n  Invoice: `{$e->reference}` | Status: **{$st}**\n";
                    }
                    $responseChunks[] = "\n";
                }

                // 3. E-Products
                $purs = EProductPurchase::where('user_id', $user->id)->with('items.eProduct')->orderBy('created_at', 'desc')->get();
                if ($purs->isNotEmpty()) {
                    $responseChunks[] = "📦 **Modul E-Products Premium**:\n";
                    foreach ($purs as $p) {
                        $st = $p->status === 'PAID' ? '✅ Lunas (Akses Buka)' : '⏳ Belum Dibayar';
                        $itemsStr = $p->items->map(fn($it) => $it->eProduct?->title ?? 'Modul')->implode(', ');
                        $responseChunks[] = "• **{$itemsStr}**\n  Invoice: `{$p->reference}` | Status: **{$st}**\n";
                    }
                    $responseChunks[] = "\n";
                }

                if ($regs->isEmpty() && $enrs->isEmpty() && $purs->isEmpty()) {
                    $responseChunks[] = "Anda belum memiliki riwayat transaksi di platform Amania.\nSilakan jelajahi [Katalog Event](/events), [Kursus Online](/courses), atau [E-Products](/e-products) untuk mulai beraktivitas!\n";
                }
            } else {
                $responseChunks[] = "### 🔒 Silakan Login Terlebih Dahulu\n\n";
                $responseChunks[] = "Untuk memeriksa riwayat transaksi, status tiket webinar, maupun invoice kursus dan modul digital Anda, silakan **[Masuk ke Akun Anda](/login)**.\n\n";
                $responseChunks[] = "Belum memiliki akun Amania? Anda dapat mendaftar dengan mudah di halaman **[Registrasi Akun](/register)**.\n";

                $loginCard = json_encode([
                    'type'     => 'ticket',
                    'title'    => 'Login ke Akun Amania',
                    'subtitle' => 'Periksa tiket dan riwayat transaksi Anda',
                    'badge'    => ['label' => 'Login Diperlukan', 'color' => 'blue'],
                    'detail'   => 'Buka Halaman Login',
                    'link'     => '/login',
                    'icon'     => 'ticket',
                ]);
                $responseChunks[] = "\n[CARD:{$loginCard}]\n";
            }
        }
        // ── INTENT 3: ESKALASI PERTANYAAN KOMPLEKS & FALLBACK CUSTOMER SERVICE ──
        elseif ($strongCs || ($weakCs && !$anyTopic)) {
            $responseChunks[] = "### 💬 Layanan Eskalasi Bantuan Customer Service\n\n";
            $responseChunks[] = "Terima kasih atas pertanyaan Anda. Sejalan dengan batasan sistem layanan informasi otomatis kami, untuk pertanyaan yang lebih mendalam, kendala teknis akun spesifik, penyesuaian nominal transaksi, permohonan pengembalian dana (refund), maupun permintaan khusus yang memerlukan tindakan administratif manusia, silakan langsung menghubungi **Customer Service Resmi Platform Amania**.\n\n";
            $responseChunks[] = "Tim Customer Service kami siap melayani Anda secara langsung:\n";
            $responseChunks[] = "- 📱 **WhatsApp Resmi**: [" . $this->settings->csPhone() . "](" . $this->settings->csWaUrl() . ")\n";
            $responseChunks[] = "- ⏰ **Jam Operasional**: Setiap hari (" . $this->settings->csHours() . ")\n";
            $responseChunks[] = "- 🌐 **Halaman Pusat Bantuan**: [Pusat Bantuan Amania](/support)\n\n";
            $responseChunks[] = "Silakan klik tombol di bawah untuk langsung terhubung dengan tim Customer Service via WhatsApp:\n\n";

            $csCard = json_encode([
                'type'     => 'cs',
                'title'    => 'Hubungi Customer Service Amania',
                'subtitle' => 'Chat Langsung dengan Tim Human Support',
                'badge'    => ['label' => 'Bantuan Cepat', 'color' => 'green'],
                'detail'   => 'WhatsApp: ' . $this->settings->csPhone(),
                'link'     => $this->settings->csWaUrl(),
                'icon'     => 'headset',
            ]);
            $responseChunks[] = "[CARD:{$csCard}]\n";
        }
        // ── INTENT 4: WEBINAR / EVENT & SISA KUOTA ──
        elseif ($topicEvent) {
            // Pisahkan webinar yang masih tersedia dari yang sudah selesai (selaras dengan konteks Gemini).
            $now = now();
            $allEvents = Event::orderBy('start_time', 'asc')->get();
            $events = $allEvents
                ->filter(fn ($ev) => EventSchedule::status($ev->start_time, $ev->end_time, $now) !== EventSchedule::FINISHED)
                ->values();
            $finishedEvents = $allEvents
                ->filter(fn ($ev) => EventSchedule::status($ev->start_time, $ev->end_time, $now) === EventSchedule::FINISHED)
                ->sortByDesc(fn ($ev) => $ev->end_time ?? $ev->start_time)
                ->values();

            $responseChunks[] = "### 📅 Penyelenggaraan Webinar & Seminar Daring Amania:\n\n";

            if ($events->isEmpty()) {
                // Jujur: tidak ada yang bisa ditawarkan. Jangan tampilkan kuota/kartu pendaftaran untuk event yang sudah lewat.
                $responseChunks[] = "Saat ini **belum ada webinar yang akan datang maupun sedang berlangsung**. Semua webinar sebelumnya sudah selesai dan pendaftarannya ditutup.\n\n";

                if ($finishedEvents->isNotEmpty()) {
                    $responseChunks[] = "Webinar terakhir yang sudah terselenggara:\n";
                    foreach ($finishedEvents->take(3) as $ev) {
                        $responseChunks[] = "• {$ev->title} — selesai " . EventSchedule::format($ev->end_time ?? $ev->start_time, false) . "\n";
                    }
                    $responseChunks[] = "\n";
                }

                $responseChunks[] = "Sambil menunggu jadwal baru, Anda bisa menjelajahi **[Kursus Online](/courses)** dan **[E-Products Premium](/e-products)**, atau pantau halaman **[Katalog Webinar](/events)** secara berkala.\n";
            } else {
                $responseChunks[] = "Berikut webinar yang masih tersedia beserta **status sisa kuota kursi real-time**:\n\n";
            }

            foreach ($events as $ev) {
                $regCount = Registration::where('event_id', $ev->id)->whereIn('status', ['verified', 'pending'])->count();
                $rem = $ev->quota === null ? null : max(0, (int) $ev->quota - $regCount); // null = tanpa batas kuota
                $priceStr = $ev->basic_price == 0 ? 'GRATIS' : 'Rp ' . number_format($ev->basic_price, 0, ',', '.');
                $statusQuota = ($rem !== null && $rem <= 10) ? "🔥 **Hampir Penuh!**" : "Tersedia";

                $responseChunks[] = "• **[{$ev->title}](/events/{$ev->slug})**\n";
                $responseChunks[] = "  - ⏰ Jadwal: " . ($ev->start_time ? EventSchedule::format($ev->start_time) . ' WIB' : 'TBA')
                    . (EventSchedule::status($ev->start_time, $ev->end_time, $now) === EventSchedule::ONGOING ? ' · **sedang berlangsung**' : '') . "\n";
                $responseChunks[] = "  - 📍 Venue: {$ev->venue}\n";
                $responseChunks[] = "  - 💰 Biaya: {$priceStr} (Tier Premium: Rp " . number_format($ev->premium_price ?? 0, 0, ',', '.') . ")\n";
                $responseChunks[] = "  - 👥 Sisa Kuota: **" . ($rem === null ? 'tanpa batas' : "{$rem} slot kursi") . "** ({$statusQuota})\n\n";

                $card = json_encode([
                    'type'     => 'event',
                    'title'    => $ev->title,
                    'subtitle' => 'Sisa Kuota: ' . ($rem === null ? 'tanpa batas' : "{$rem} kursi") . " | Biaya: {$priceStr}",
                    'badge'    => ['label' => $rem === null ? 'Terbuka' : "{$rem} Slot", 'color' => ($rem !== null && $rem <= 10) ? 'red' : 'blue'],
                    'detail'   => $ev->venue,
                    'link'     => "/events/{$ev->slug}",
                    'icon'     => 'calendar',
                ]);
                $responseChunks[] = "[CARD:{$card}]\n";
            }
        }
        // ── INTENT 5: E-PRODUCTS PREMIUM (MODUL KOMERSIAL) ──
        elseif ($topicEproduct) {
            $eproducts = EProduct::where('is_published', true)->with('category')->get();
            $responseChunks[] = "### 📦 Modul Komersial E-Products Premium Amania:\n\n";
            $responseChunks[] = "Produk digital siap pakai dengan sistem **sekali beli, akses selamanya (lifetime access)**:\n\n";

            foreach ($eproducts as $ep) {
                $priceStr = $ep->price == 0 ? 'GRATIS' : 'Rp ' . number_format($ep->price, 0, ',', '.');
                $catName = $ep->category?->name ?? 'Digital Assets';

                $responseChunks[] = "• **[{$ep->title}](/e-products/{$ep->slug})**\n";
                $responseChunks[] = "  - 📂 Kategori: {$catName}\n";
                $responseChunks[] = "  - 💵 Harga: **{$priceStr}**\n";
                $responseChunks[] = "  - 📝 Deskripsi: " . mb_substr(strip_tags((string) $ep->description), 0, 120) . "...\n\n";

                $card = json_encode([
                    'type'     => 'eproduct',
                    'title'    => $ep->title,
                    'subtitle' => "Kategori: {$catName}",
                    'badge'    => ['label' => $priceStr, 'color' => 'violet'],
                    'detail'   => 'Akses Selamanya',
                    'link'     => "/e-products/{$ep->slug}",
                    'icon'     => 'package',
                ]);
                $responseChunks[] = "[CARD:{$card}]\n";
            }
        }
        // ── INTENT 6: KURSUS ONLINE PELATIHAN DIGITAL ──
        elseif ($topicCourse) {
            $courses = Course::where('is_published', true)->with('category')->get();
            $responseChunks[] = "### 🎓 Kelas Pelatihan Kursus Online Amania:\n\n";
            $responseChunks[] = "Platform LMS terstruktur dengan video panduan materi, modul praktis, ujian evaluasi, dan **e-sertifikat resmi**:\n\n";

            foreach ($courses as $c) {
                $priceStr = $c->price == 0 ? 'GRATIS' : 'Rp ' . number_format($c->price, 0, ',', '.');
                $catName = $c->category?->name ?? 'Teknologi';

                $responseChunks[] = "• **[{$c->title}](/courses/{$c->slug})**\n";
                $responseChunks[] = "  - 🎯 Level: " . ucfirst($c->level ?? 'Semua Level') . " | Kategori: {$catName}\n";
                $responseChunks[] = "  - 💰 Biaya: **{$priceStr}**\n";
                $responseChunks[] = "  - 📝 Ringkasan: " . mb_substr(strip_tags((string) $c->description), 0, 120) . "...\n\n";

                $card = json_encode([
                    'type'     => 'course',
                    'title'    => $c->title,
                    'subtitle' => "Level: " . ucfirst($c->level ?? 'Semua') . " | {$catName}",
                    'badge'    => ['label' => $priceStr, 'color' => 'green'],
                    'detail'   => 'Bersertifikat Resmi',
                    'link'     => "/courses/{$c->slug}",
                    'icon'     => 'course',
                ]);
                $responseChunks[] = "[CARD:{$card}]\n";
            }
        }
        // ── INTENT 7: PANDUAN PENDAFTARAN & METODE PEMBAYARAN TERPADU ──
        elseif ($topicPayment) {
            $responseChunks[] = "### 💳 Panduan Transaksi & Pembayaran Platform Digital Terpadu:\n\n";
            $responseChunks[] = "Platform Amania mengintegrasikan seluruh alur pembayaran digital untuk ketiga layanan:\n\n";
            $responseChunks[] = "1. **Metode Pembayaran Tersedia**:\n";
            $responseChunks[] = "   - **QRIS Dinamis / Manual**: Mendukung seluruh aplikasi e-wallet (GoPay, OVO, Dana, ShopeePay) serta Mobile Banking (BCA, Mandiri, BRI, BNI, dll).\n";
            $responseChunks[] = "   - **Transfer Bank Manual**: Transfer rekening panitia dengan konfirmasi upload bukti transfer.\n\n";
            $responseChunks[] = "2. **Alur Transaksi Per Layanan**:\n";
            $responseChunks[] = "   - **Webinar**: Pilih acara -> Pilih tier (Free/Premium) -> Bayar -> Upload bukti -> Tiket & QR Code terbit dalam status `verified`.\n";
            $responseChunks[] = "   - **E-Product**: Checkout modul -> Bayar via QRIS/Tripay -> File modul langsung terbuka di menu Unduhan saya.\n";
            $responseChunks[] = "   - **Kursus Online**: Enroll kelas -> Selesaikan pembayaran -> Akses seluruh video lesson & modul langsung aktif.\n\n";
            $responseChunks[] = "3. **Waktu Verifikasi**: Sistem otomatis memverifikasi pembayaran gateway instan. Untuk transfer manual, admin memverifikasi maksimal 1x24 jam kerja.\n";
        }
        // ── INTENT 8: FALLBACK JIKA PERTANYAAN KOMPLEKS ATAU TIDAK DIKENALI ──
        elseif (mb_strlen($q) > 60 || $this->hasTerm($q, ['kenapa', 'mengapa', 'bagaimana'], true)) {
            $responseChunks[] = "### 💬 Layanan Bantuan Customer Service\n\n";
            $responseChunks[] = "Maaf, sistem asisten AI otomatis belum memiliki informasi yang cukup detail mengenai hal tersebut, atau pertanyaan Anda membutuhkan penanganan khusus dari pihak pengelola platform.\n\n";
            $responseChunks[] = "Untuk mendapatkan bantuan secara langsung, silakan hubungi **Customer Service Amania**:\n";
            $responseChunks[] = "- 📱 **WhatsApp Resmi**: [" . $this->settings->csPhone() . "](" . $this->settings->csWaUrl() . ")\n";
            $responseChunks[] = "- ⏰ **Jam Layanan**: " . $this->settings->csHours() . "\n";
            $responseChunks[] = "- 🌐 **Pusat Bantuan**: [Halaman Support](/support)\n\n";

            $csCard = json_encode([
                'type'     => 'cs',
                'title'    => 'Hubungi Customer Service Amania',
                'subtitle' => 'Bantuan Langsung Tim Support',
                'badge'    => ['label' => 'CS Online', 'color' => 'green'],
                'detail'   => 'WhatsApp: ' . $this->settings->csPhone(),
                'link'     => $this->settings->csWaUrl(),
                'icon'     => 'headset',
            ]);
            $responseChunks[] = "[CARD:{$csCard}]\n";
        }
        // ── DEFAULT: OVERVIEW LAYANAN DIGITAL TERPADU ──
        else {
            $responseChunks[] = "Halo! Saya **Amania Digital Assistant**, asisten AI cerdas berarsitektur **Hibrida RAG (Retrieval-Augmented Generation) + Integrasi Data Transaksional Dinamis** pada **Platform Layanan Digital Terpadu Amania**.\n\n";
            $responseChunks[] = "Platform kami mengintegrasikan 3 layanan digital utama dalam satu akun:\n\n";
            $responseChunks[] = "1. 📅 **[Webinar & Seminar Daring](/events)**: Jadwal seminar interaktif, sisa kuota kursi real-time, dan e-tiket bersertifikat.\n";
            $responseChunks[] = "2. 📦 **[Modul E-Products Premium](/e-products)**: E-book panduan, source code template, dan modul digital berlisensi akses selamanya.\n";
            $responseChunks[] = "3. 🎓 **[Kelas Pelatihan Kursus Online](/courses)**: Video materi kurikulum terstruktur, evaluasi ujian kuis, dan sertifikasi kelulusan resmi.\n\n";
            $responseChunks[] = "💡 *Apa yang ingin Anda ketahui? Anda bisa menanyakan info webinar, rekomendasi kursus, katalog modul e-product, atau mengetikkan kode tiket (`TK-...`) / no. invoice (`INV-...`) untuk melacak status transaksi secara langsung.*\n";
        }

        return $responseChunks;
    }
}
