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
        // ── INTENT 3B: PENCARIAN KATALOG BERDASARKAN KATA KUNCI ("ada buku tentang X?", "harga Y", "termahal") ──
        // null = pertanyaan tidak memuat kata kunci spesifik → lanjut ke daftar umum di bawah.
        elseif (($found = $this->catalogSearch($q, $topicEvent, $topicEproduct, $topicCourse, $topicPayment || $weakCs)) !== null) {
            $responseChunks = $found;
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

    /** Kata umum yang tidak membedakan satu item katalog dengan item lain (bukan kata kunci pencarian). */
    private const STOPWORDS = [
        'ada', 'adakah', 'apa', 'apakah', 'saja', 'aja', 'yang', 'yg', 'untuk', 'utk', 'buat', 'tentang', 'soal', 'mengenai', 'terkait',
        'seputar', 'dengan', 'dan', 'atau', 'di', 'ke', 'dari', 'pada', 'ini', 'itu', 'tsb', 'saya', 'aku', 'kami', 'kita', 'anda', 'kamu',
        'kak', 'kakak', 'min', 'admin', 'mas', 'mbak', 'pak', 'bu', 'bro', 'sis', 'gan', 'halo', 'hai', 'hi', 'tolong', 'mohon', 'bisa', 'boleh',
        'mau', 'ingin', 'pengen', 'pingin', 'lagi', 'sedang', 'cari', 'mencari', 'carikan', 'beli', 'membeli', 'jual', 'dijual', 'punya',
        'rekomendasi', 'rekomendasikan', 'sarankan', 'saran', 'cocok', 'bagus', 'terbaik', 'populer', 'menarik', 'premium', 'digital',
        'harga', 'harganya', 'berapa', 'biaya', 'biayanya', 'tarif', 'bayar', 'ya', 'yah', 'dong', 'deh', 'nih', 'sih', 'kah', 'kok', 'tidak',
        'gak', 'nggak', 'ngga', 'ga', 'enggak', 'belum', 'sudah', 'udah', 'tersedia', 'sedia', 'online', 'daring', 'terbaru', 'baru', 'info',
        'lengkap', 'detail', 'tunjukkan', 'tampilkan', 'lihat', 'sebutkan', 'kasih', 'beri', 'berikan', 'kapan', 'mana', 'dimana', 'jam',
        'tanggal', 'jadwal', 'waktu', 'dalam', 'dekat', 'terdekat', 'akan', 'datang', 'mendatang', 'bulan', 'minggu', 'hari', 'sekarang',
        'saat', 'kini', 'masih', 'buka', 'dibuka', 'sisa', 'kuota', 'kursi', 'slot', 'daftar', 'mendaftar', 'ikut', 'mengikuti', 'lama',
        'webinar', 'event', 'seminar', 'acara', 'workshop', 'e', 'product', 'products', 'produk', 'eproduct', 'modul', 'ebook', 'book',
        'buku', 'template', 'kursus', 'course', 'courses', 'kelas', 'pelatihan', 'belajar', 'materi', 'dr', 'prof', 'paling', 'termahal',
        'mahal', 'termurah', 'murah', 'gratis', 'free', 'gratisan', 'tanpa', 'sertifikat', 'bersertifikat', 'akses', 'video',
        // kata obrolan sehari-hari
        'kalo', 'kalau', 'klo', 'jika', 'bila', 'apabila', 'disini', 'sini', 'situ', 'disitu', 'relevan', 'sesuai', 'amania', 'gimana',
        'bagaimana', 'gmn', 'tau', 'tahu', 'kira', 'kira2', 'kayak', 'seperti', 'semacam', 'sejenis', 'jenis', 'macam', 'bagi', 'agar',
        'supaya', 'biar', 'bantu', 'membantu', 'butuh', 'perlu', 'memerlukan', 'pelajari', 'mempelajari', 'paham', 'memahami', 'dapat',
        'mendapatkan', 'nanya', 'tanya', 'bertanya', 'mohon', 'terima', 'kasih', 'makasih', 'selamat', 'pagi', 'siang', 'sore', 'malam',
        'salam', 'assalamualaikum', 'permisi', 'maaf', 'sebenarnya', 'pengin', 'kepengen', 'juga', 'lain', 'lainnya', 'banyak', 'beberapa',
    ];

    /** Kata umum, termasuk bentuk berpartikel ("kursusnya", "adakah", "bisakah"). */
    private function isStopword(string $t): bool
    {
        if (in_array($t, self::STOPWORDS, true)) {
            return true;
        }
        foreach (['nya', 'kah', 'lah'] as $suffix) {
            if (str_ends_with($t, $suffix) && in_array(mb_substr($t, 0, -mb_strlen($suffix)), self::STOPWORDS, true)) {
                return true;
            }
        }
        return false;
    }

    /** Pecah teks menjadi token huruf/angka (HTML & entitas dibersihkan). */
    private function tokens(string $text): array
    {
        $text = mb_strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [], fn ($t) => $t !== ''));
    }

    /**
     * Kata kunci cocok dengan token bila sama persis, kata kunci awalan token ("informati" ~ "informatika"),
     * atau kata kunci = token + imbuhan umum ("peternakan" ~ "peternak"). Imbuhan lain tidak dianggap sama
     * agar nama produk spesifik tidak tertukar ("presentasiku" ≠ "presentasi").
     */
    private function tokenHit(string $kw, array $tokens): bool
    {
        foreach ($tokens as $t) {
            if ($t === $kw || (mb_strlen($kw) >= 4 && str_starts_with($t, $kw))) {
                return true;
            }
            if (mb_strlen($t) >= 5 && str_starts_with($kw, $t)
                && in_array(mb_substr($kw, mb_strlen($t)), ['an', 'nya', 'kan', 'i'], true)) {
                return true;
            }
        }
        return false;
    }

    /** Kumpulan item yang dicari: hanya e-product/kursus TERBIT, ditambah webinar bila diminta. */
    private function searchPool(bool $wantEvent, bool $wantEproduct, bool $wantCourse, bool $freeOnly): \Illuminate\Support\Collection
    {
        $items = collect();
        if ($wantEproduct) {
            foreach (EProduct::where('is_published', true)->with('category')->get() as $p) {
                $items->push(['type' => 'eproduct', 'model' => $p, 'title' => $p->title, 'cat' => $p->category?->name, 'desc' => $p->description, 'price' => (int) $p->price]);
            }
        }
        if ($wantCourse) {
            foreach (Course::where('is_published', true)->with('category')->get() as $c) {
                $items->push(['type' => 'course', 'model' => $c, 'title' => $c->title, 'cat' => $c->category?->name, 'desc' => $c->description, 'price' => (int) $c->price]);
            }
        }
        if ($wantEvent) {
            foreach (Event::orderByDesc('start_time')->get() as $e) {
                $items->push(['type' => 'event', 'model' => $e, 'title' => $e->title, 'cat' => null, 'desc' => $e->description, 'price' => (int) $e->basic_price]);
            }
        }

        return $freeOnly ? $items->filter(fn ($i) => $i['price'] === 0)->values() : $items;
    }

    /**
     * Skor kecocokan kata kunci: judul (3), kategori (2), deskripsi (1). Kata yang tidak muncul di item mana pun
     * tidak membantu, dan kata yang muncul di sebagian besar item tidak membedakan (mirip IDF); keduanya diabaikan
     * selama masih ada kata kunci lain yang lebih spesifik.
     */
    private function scoreItems(\Illuminate\Support\Collection $items, array $keywords): \Illuminate\Support\Collection
    {
        $items = $items->map(fn ($i) => $i + [
            'tt' => $this->tokens($i['title']), 'ct' => $this->tokens((string) $i['cat']), 'dt' => $this->tokens((string) $i['desc']),
        ]);

        $df = [];
        foreach ($keywords as $kw) {
            $df[$kw] = $items->filter(fn ($i) => $this->tokenHit($kw, $i['tt']) || $this->tokenHit($kw, $i['ct']) || $this->tokenHit($kw, $i['dt']))->count();
        }
        $eff = array_values(array_filter($keywords, fn ($kw) => $df[$kw] > 0));
        if (count($eff) > 1) {
            $limit = max(3, (int) floor($items->count() * 0.4));
            $rare = array_values(array_filter($eff, fn ($kw) => $df[$kw] <= $limit));
            $eff = $rare ?: $eff;
        }
        if (!$eff) {
            return collect();
        }

        $items = $items->map(function ($i) use ($eff) {
            $score = 0;
            $titleHits = 0;
            $descHits = 0;
            foreach ($eff as $kw) {
                if ($this->tokenHit($kw, $i['tt'])) { $score += 3; $titleHits++; }
                elseif ($this->tokenHit($kw, $i['ct'])) { $score += 2; $titleHits++; }
                elseif ($this->tokenHit($kw, $i['dt'])) { $score += 1; $descHits++; }
            }
            // Cukup satu kata di judul/kategori; dari deskripsi saja harus mayoritas kata kunci (kurangi kecocokan kebetulan).
            $i['score'] = ($titleHits > 0 || $descHits >= max(2, (int) ceil(count($eff) * 0.6))) ? $score : 0;
            return $i;
        })->filter(fn ($i) => $i['score'] > 0);

        $best = $items->max('score') ?? 0;

        return $items->filter(fn ($i) => $i['score'] >= $best * 0.7)->sortByDesc('score')->values();
    }

    /**
     * Pencarian katalog untuk mesin fallback: hanya item TERBIT (e-product/kursus), cocok dengan kata kunci pada
     * judul (bobot 3), kategori (2), atau deskripsi (1). Bila tidak ada yang cocok, jawab jujur "belum ada"
     * alih-alih menampilkan seluruh katalog. Mengembalikan null bila pertanyaan tidak memuat kata kunci spesifik.
     */
    private function catalogSearch(string $q, bool $topicEvent, bool $topicEproduct, bool $topicCourse, bool $notSearch): ?array
    {
        // Pertanyaan pembayaran atau keluhan ("ada error di materi kelas X") bukan pencarian katalog.
        if ($notSearch) {
            return null;
        }
        $anyCatalogTopic = $topicEvent || $topicEproduct || $topicCourse;
        $shopCue = $this->hasTerm($q, ['harga', 'beli', 'membeli', 'jual', 'cari', 'carikan', 'rekomendasi', 'rekomendasikan']);
        if (!$anyCatalogTopic && !$shopCue) {
            return null;
        }

        $sort = match (true) {
            $this->hasTerm($q, ['termahal', 'paling mahal']) => 'desc',
            $this->hasTerm($q, ['termurah', 'paling murah']) => 'asc',
            default => null,
        };
        $freeOnly = $this->hasTerm($q, ['gratis', 'gratisan', 'free'], true);
        $keywords = array_values(array_unique(array_filter(
            $this->tokens($q),
            fn ($t) => mb_strlen($t) >= 2 && !$this->isStopword($t) && !ctype_digit($t)
        )));
        if (!$keywords && !$sort && !$freeOnly) {
            return null;
        }

        // Cakupan: sesuai topik yang disebut; tanpa topik (mis. "harga Presentasiku") → semua jenis.
        $wantEvent = $topicEvent || !$anyCatalogTopic;
        $wantEproduct = $topicEproduct || !$anyCatalogTopic;
        $wantCourse = $topicCourse || !$anyCatalogTopic;
        if ($sort || $freeOnly) {
            $wantEvent = $wantEvent && !$wantEproduct && !$wantCourse; // harga relevan untuk produk & kursus
        }

        $items = $this->searchPool($wantEvent, $wantEproduct, $wantCourse, $freeOnly);
        if ($keywords) {
            $found = $this->scoreItems($items, $keywords);
            // Topik bisa tertebak terlalu sempit ("belajar parenting" → kursus, padahal produknya e-product):
            // bila tidak ada yang cocok, cari di seluruh katalog sebelum menjawab "belum ada".
            // Pesan "belum ada" tetap menyebut jenis yang ditanyakan pengguna.
            if ($found->isEmpty() && $anyCatalogTopic && !($wantEvent && $wantEproduct && $wantCourse)) {
                $found = $this->scoreItems($this->searchPool(!($sort || $freeOnly), true, true, $freeOnly), $keywords);
            }
            $items = $found;
        }
        if ($sort) {
            $items = $sort === 'desc' ? $items->sortByDesc('price') : $items->filter(fn ($i) => $i['price'] > 0)->sortBy('price');
        }
        $items = $items->values()->take($sort ? 3 : 5);

        $kinds = array_values(array_filter([$wantEvent ? 'webinar' : null, $wantCourse ? 'kursus' : null, $wantEproduct ? 'e-product' : null]));
        $what = count($kinds) > 1 ? implode(', ', array_slice($kinds, 0, -1)) . ', atau ' . end($kinds) : $kinds[0];
        $whatAnd = count($kinds) > 1 ? implode(', ', array_slice($kinds, 0, -1)) . ' dan ' . end($kinds) : $kinds[0];
        $topicLabel = $keywords ? '“' . implode(' ', $keywords) . '”' : null;

        if ($items->isEmpty()) {
            $chunks = ["Maaf, saat ini **belum ada {$what}**" . ($topicLabel ? " yang sesuai dengan {$topicLabel}" : ($freeOnly ? ' yang gratis' : '')) . " di katalog Amania. 🙏\n\n"];
            $links = array_filter([
                $wantEvent ? '[Katalog Webinar](/events)' : null,
                $wantCourse ? '[Kursus Online](/courses)' : null,
                $wantEproduct ? '[E-Products](/e-products)' : null,
            ]);
            $chunks[] = 'Anda bisa melihat pilihan lain di ' . implode(', ', $links) . ', atau hubungi [Customer Service](' . $this->settings->csWaUrl() . ") bila mencari materi tertentu.\n";
            return $chunks;
        }

        $intro = match (true) {
            $sort === 'desc' => "Berikut {$whatAnd} dengan harga **tertinggi** di Amania:\n\n",
            $sort === 'asc' => "Berikut {$whatAnd} berbayar dengan harga **terendah** di Amania:\n\n",
            $freeOnly && !$keywords => "Berikut {$whatAnd} yang bisa Anda dapatkan **gratis**:\n\n",
            default => "Berikut yang saya temukan" . ($topicLabel ? " untuk {$topicLabel}" : '') . ":\n\n",
        };
        $chunks = [$intro];
        $cards = app(CatalogCards::class);
        $now = now();

        foreach ($items as $i) {
            $m = $i['model'];
            $price = CatalogCards::rupiah($i['price']);
            if ($i['type'] === 'event') {
                $status = EventSchedule::status($m->start_time, $m->end_time, $now);
                $statusLabel = match ($status) {
                    EventSchedule::FINISHED => 'sudah selesai',
                    EventSchedule::ONGOING => 'sedang berlangsung',
                    default => 'akan datang',
                };
                $chunks[] = "• **[{$m->title}](/events/{$m->slug})** · _{$statusLabel}_\n";
                $chunks[] = '  ⏰ ' . ($m->start_time ? EventSchedule::format($m->start_time) . ' WIB' : 'Jadwal menyusul')
                    . " · 📍 {$m->venue} · 💰 {$price}"
                    . ($m->premium_price ? ' (Premium: ' . CatalogCards::rupiah((int) $m->premium_price) . ')' : '') . "\n\n";
                $card = $cards->event($m);
            } else {
                $base = $i['type'] === 'course' ? '/courses' : '/e-products';
                $chunks[] = "• **[{$m->title}]({$base}/{$m->slug})** — **{$price}**"
                    . ($i['cat'] ? " · {$i['cat']}" : '') . "\n";
                $card = $i['type'] === 'course' ? $cards->course($m) : $cards->eproduct($m);
            }
            $chunks[] = CatalogCards::marker($card);
        }

        return $chunks;
    }
}
