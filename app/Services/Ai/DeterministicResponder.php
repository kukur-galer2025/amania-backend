<?php

namespace App\Services\Ai;

use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\EProduct;
use App\Models\EProductPurchase;
use App\Models\Event;
use App\Models\Registration;

/**
 * Jawaban TINGKAT A: tanpa LLM.
 *
 * Aturan:
 *  - FAKTA selalu diambil langsung dari database saat itu juga (bukan dari cache katalog) → real time.
 *  - Teks hanyalah templat di sekeliling fakta tersebut; tidak ada klaim yang tidak berasal dari data.
 *  - Nada hangat: sapaan sesuai waktu (WIB), nama depan pengguna, variasi kalimat, tawaran lanjutan.
 *  - Kepemilikan data tetap difilter user_id (lewat TransactionLookup).
 *  - Bila tidak yakin / tidak ada yang bisa dijawab dengan pasti → kembalikan null agar router menaikkan ke LLM.
 *  - Bila database gagal, pengecualian dibiarkan naik; pemanggil menjawab jujur ("tidak dapat memeriksa"), bukan mengarang.
 */
class DeterministicResponder
{
    private const MAX_LIST = 6;

    public function __construct(
        private AssistantSettings $settings,
        private TransactionLookup $lookup,
    ) {
    }

    /** @return string[]|null potongan jawaban, atau null bila harus dinaikkan ke LLM */
    public function respond(RouteDecision $d, string $message, $user): ?array
    {
        $v = abs(crc32(mb_strtolower(trim($message)))) % 3; // variasi deterministik: pesan sama → jawaban sama

        return match ($d->intent) {
            'greeting'        => $this->greeting($user, $v),
            'thanks'          => $this->thanks($user, $v),
            'cs_contact'      => $this->csContact($v),
            'ticket_lookup'   => $this->ticketLookup($d, $message, $user),
            'my_transactions' => $this->myTransactions($user, $v),
            'event_info'      => $this->events($v),
            'course_info'     => $this->courses($v),
            'eproduct_info'   => $this->eproducts($v),
            'faq'             => $this->faq($d, $v),
            default           => null,
        };
    }

    // ───────────── helper ─────────────

    private function firstName($user): ?string
    {
        if (!$user || !trim((string) $user->name)) {
            return null;
        }
        $first = explode(' ', trim((string) $user->name))[0];
        $first = preg_replace('/[^\p{L}\p{N}\'.-]/u', '', $first) ?? '';

        return $first !== '' ? mb_substr($first, 0, 30) : null;
    }

    /** Judul dari database dipakai di teks Markdown: buang karakter yang bisa merusak tautan. */
    private function t(?string $v): string
    {
        return trim(str_replace(['[', ']', '(', ')', '`', '*', '_', '<', '>'], '', (string) $v));
    }

    private function dayPart(): string
    {
        $h = (int) now()->timezone('Asia/Jakarta')->format('G');

        return match (true) {
            $h >= 4 && $h < 11  => 'pagi',
            $h >= 11 && $h < 15 => 'siang',
            $h >= 15 && $h < 18 => 'sore',
            default             => 'malam',
        };
    }

    private function rupiah(int|float $n): string
    {
        return $n == 0 ? 'GRATIS' : 'Rp ' . number_format($n, 0, ',', '.');
    }

    private function card(array $card): string
    {
        return '[CARD:' . json_encode($card, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "]\n";
    }

    private function csCard(): array
    {
        return [
            'type'     => 'cs',
            'title'    => 'Hubungi Customer Service Amania',
            'subtitle' => 'Bantuan langsung oleh Tim Support',
            'badge'    => ['label' => 'CS Online', 'color' => 'green'],
            'detail'   => 'WhatsApp: ' . $this->settings->csPhone(),
            'link'     => $this->settings->csWaUrl(),
            'icon'     => 'headset',
        ];
    }

    // ───────────── sapaan & terima kasih ─────────────

    private function greeting($user, int $v): array
    {
        $name = $this->firstName($user);
        $bot  = $this->t((string) ($this->settings->all()['bot_name'] ?? 'Amania Digital AI')) ?: 'Amania Digital AI';
        $part = $this->dayPart();
        $who  = $name ? ", {$name}" : '';

        $open = [
            "Selamat {$part}{$who}! 👋 Saya **{$bot}**, siap membantu Anda.",
            "Halo{$who}, selamat {$part}! 😊 Saya **{$bot}**.",
            "Hai{$who}! Selamat {$part} 👋 Senang bertemu Anda, saya **{$bot}**.",
        ][$v];

        $ask = [
            "Mau lihat jadwal webinar, cari kursus, atau cek status tiket Anda?",
            "Ada yang bisa saya bantu? Misalnya jadwal webinar, katalog kursus, modul e-product, atau status tiket.",
            "Silakan tanyakan seputar webinar, kursus online, e-product, atau transaksi Anda.",
        ][$v];

        return ["{$open}\n\n{$ask}\n"];
    }

    private function thanks($user, int $v): array
    {
        $name = $this->firstName($user);
        $who  = $name ? ", {$name}" : '';

        return [[
            "Sama-sama{$who}! 😊 Kalau masih ada yang ingin ditanyakan, saya siap membantu.\n",
            "Senang bisa membantu{$who}! 🙌 Jangan ragu bertanya lagi kapan saja ya.\n",
            "Dengan senang hati{$who}! Kalau ada hal lain seputar webinar, kursus, atau e-product, tinggal tanya saja. 😊\n",
        ][$v]];
    }

    // ───────────── Customer Service ─────────────

    private function csContact(int $v): array
    {
        $lead = [
            "Tentu, tim Customer Service kami siap membantu Anda. 💬",
            "Baik, berikut kontak Customer Service Amania yang bisa Anda hubungi. 💬",
            "Siap! Untuk bantuan langsung, Anda bisa menghubungi tim Customer Service kami. 💬",
        ][$v];

        return [
            "{$lead}\n\n",
            "- 📱 **WhatsApp**: [" . $this->settings->csPhone() . "](" . $this->settings->csWaUrl() . ")\n",
            "- ⏰ **Jam layanan**: " . $this->settings->csHours() . "\n",
            "- 🌐 **Pusat Bantuan**: [Halaman Support](/support)\n\n",
            $this->card($this->csCard()),
        ];
    }

    // ───────────── tiket / invoice ─────────────

    private function loginCard(string $subtitle): array
    {
        return [
            'type'     => 'ticket',
            'title'    => 'Silakan Login',
            'subtitle' => $subtitle,
            'badge'    => ['label' => 'Login Diperlukan', 'color' => 'yellow'],
            'detail'   => 'Buka Halaman Login',
            'link'     => '/login',
            'icon'     => 'alert',
        ];
    }

    private function ticketLookup(RouteDecision $d, string $message, $user): ?array
    {
        $code = (string) ($d->entities['code'] ?? '');

        if (!$user) {
            return [
                "Demi menjaga privasi, detail tiket atau invoice hanya bisa dilihat oleh pemilik akunnya. 🔒\n\n",
                "Silakan **[masuk ke akun Anda](/login)** dulu, lalu tanyakan lagi kode `{$code}` ya. Belum punya akun? Anda bisa [mendaftar di sini](/register).\n\n",
                $this->card($this->loginCard("Kode: {$code}")),
            ];
        }

        // Kepemilikan: extract() selalu memfilter user_id.
        $found = $this->lookup->extract($message, $user);
        $out = [];

        if ($found['ticket']) {
            $reg = $found['ticket'];
            $ev  = $reg->event;
            [$label, $color, $icon] = match ($reg->status) {
                'verified' => ['aktif ✅', 'green', 'check'],
                'pending'  => ['sedang menunggu verifikasi ⏳', 'yellow', 'clock'],
                'rejected' => ['ditolak ❌', 'red', 'alert'],
                default    => [(string) $reg->status, 'blue', 'ticket'],
            };
            $title = $this->t($ev?->title ?? 'Webinar Amania');
            $out[] = "Tiket `{$reg->ticket_code}` untuk **{$title}** saat ini berstatus **{$label}**.\n\n";
            $out[] = '- Peserta: ' . $this->t($reg->name) . "\n- Tier: " . strtoupper($reg->tier ?? 'free') . "\n";
            if ($reg->status === 'verified' && $ev && $ev->join_link) {
                $out[] = "- Akses acara: [Masuk ke sesi live]({$ev->join_link})\n";
            } elseif ($reg->status === 'rejected') {
                $out[] = '- Alasan penolakan: ' . ($this->t($reg->rejection_reason) ?: 'Bukti pembayaran belum jelas.') . "\n";
                $out[] = "\nAnda bisa mengunggah ulang bukti pembayaran di menu tiket, atau hubungi Customer Service bila ada kendala.\n";
            } elseif ($reg->status === 'pending') {
                $out[] = "\nTim kami sedang memeriksa pembayaran Anda. Biasanya selesai maksimal 1×24 jam kerja.\n";
            }
            $out[] = "\n" . $this->card([
                'type' => 'ticket', 'title' => (string) $reg->ticket_code, 'subtitle' => $title,
                'badge' => ['label' => strtoupper((string) $reg->status), 'color' => $color],
                'detail' => 'Status: ' . $label, 'link' => '/dashboard/ticket', 'icon' => $icon,
            ]);
        }

        if ($found['course_enrollment']) {
            $enr = $found['course_enrollment'];
            $crs = $enr->course;
            $paid = $enr->status === 'PAID';
            $label = match ($enr->status) {
                'PAID' => 'lunas ✅ (materi sudah bisa diakses)',
                'UNPAID' => 'belum dibayar ⏳',
                'EXPIRED' => 'kedaluwarsa ⚠️',
                default => (string) $enr->status,
            };
            $title = $this->t($crs?->title ?? 'Kursus Amania');
            $out[] = "Invoice `{$enr->reference}` untuk kursus **{$title}** berstatus **{$label}**. Total: " . $this->rupiah((float) $enr->amount) . ".\n\n";
            $out[] = $this->card([
                'type' => 'course', 'title' => (string) $enr->reference, 'subtitle' => $title,
                'badge' => ['label' => strtoupper((string) $enr->status), 'color' => $paid ? 'green' : 'yellow'],
                'detail' => 'Status: ' . $label, 'link' => $paid ? '/my-courses' : ($crs ? "/courses/{$crs->slug}" : '/courses'), 'icon' => 'course',
            ]);
        }

        if ($found['eproduct_purchase']) {
            $pur = $found['eproduct_purchase'];
            $paid = $pur->status === 'PAID';
            $label = match ($pur->status) {
                'PAID' => 'lunas ✅ (file siap diunduh)',
                'UNPAID' => 'belum dibayar ⏳',
                default => (string) $pur->status,
            };
            $items = $this->t($pur->items->map(fn ($i) => $i->eProduct?->title ?? 'Modul E-Product')->implode(', '));
            $out[] = "Invoice `{$pur->reference}` untuk **{$items}** berstatus **{$label}**. Total: " . $this->rupiah((float) $pur->amount) . ".\n\n";
            $out[] = $this->card([
                'type' => 'eproduct', 'title' => (string) $pur->reference, 'subtitle' => $items,
                'badge' => ['label' => strtoupper((string) $pur->status), 'color' => $paid ? 'green' : 'yellow'],
                'detail' => 'Status: ' . $label, 'link' => '/e-products', 'icon' => 'package',
            ]);
        }

        if ($out) {
            return $out;
        }

        // Tidak ada di akun pengguna. Jujur & aman: tidak membedakan "milik orang lain" dengan "tidak ada".
        $nm = $this->firstName($user);

        return [
            ($nm ? "{$nm}, " : '') . "saya tidak menemukan kode `{$code}` di akun Anda. 🤔\n\n",
            "Mungkin ada salah ketik, atau pemesanan dibuat dengan akun/email lain. Coba periksa kembali kodenya, atau hubungi [Customer Service via WhatsApp](" . $this->settings->csWaUrl() . ") untuk dibantu verifikasi.\n",
        ];
    }

    private function myTransactions($user, int $v): array
    {
        if (!$user) {
            return [
                "Untuk melihat tiket dan transaksi, Anda perlu masuk ke akun dulu ya. 🔒\n\n",
                "Silakan **[login di sini](/login)** — belum punya akun? [Daftar gratis](/register).\n\n",
                $this->card($this->loginCard('Periksa tiket dan riwayat transaksi Anda')),
            ];
        }

        $name = $this->firstName($user);
        $regs = Registration::where('user_id', $user->id)->with('event')->orderByDesc('created_at')->limit(10)->get();
        $enrs = CourseEnrollment::where('user_id', $user->id)->with('course')->orderByDesc('created_at')->limit(10)->get();
        $purs = EProductPurchase::where('user_id', $user->id)->with('items.eProduct')->orderByDesc('created_at')->limit(10)->get();

        if ($regs->isEmpty() && $enrs->isEmpty() && $purs->isEmpty()) {
            return [
                ($name ? "{$name}, " : '') . "Anda belum memiliki riwayat tiket atau transaksi di Amania. 🙂\n\n",
                "Kalau tertarik, silakan lihat [webinar](/events), [kursus online](/courses), atau [e-product](/e-products) kami.\n",
            ];
        }

        $out = [($name ? "Baik, {$name}! " : 'Baik! ') . "Ini ringkasan akun Anda saat ini:\n\n"];

        if ($regs->isNotEmpty()) {
            $out[] = "🎟️ **Tiket webinar**\n";
            foreach ($regs as $r) {
                $st = match ($r->status) {
                    'verified' => 'aktif ✅', 'pending' => 'menunggu verifikasi ⏳', 'rejected' => 'ditolak ❌', default => (string) $r->status,
                };
                $out[] = '- ' . $this->t($r->event?->title ?? 'Webinar') . " — `{$r->ticket_code}` · {$st}\n";
            }
            $out[] = "\n";
        }
        if ($enrs->isNotEmpty()) {
            $out[] = "🎓 **Kursus online**\n";
            foreach ($enrs as $e) {
                $st = match ($e->status) { 'PAID' => 'lunas ✅', 'UNPAID' => 'belum dibayar ⏳', 'EXPIRED' => 'kedaluwarsa ⚠️', default => (string) $e->status };
                $out[] = '- ' . $this->t($e->course?->title ?? 'Kursus') . " — `{$e->reference}` · {$st}\n";
            }
            $out[] = "\n";
        }
        if ($purs->isNotEmpty()) {
            $out[] = "📦 **E-product**\n";
            foreach ($purs as $p) {
                $st = match ($p->status) { 'PAID' => 'lunas ✅', 'UNPAID' => 'belum dibayar ⏳', default => (string) $p->status };
                $out[] = '- ' . $this->t($p->items->map(fn ($i) => $i->eProduct?->title ?? 'Modul')->implode(', ')) . " — `{$p->reference}` · {$st}\n";
            }
            $out[] = "\n";
        }
        $out[] = "Ingin detail salah satunya? Ketik kodenya (misalnya `TK-...` atau `INV-...`) dan saya cek.\n";

        return $out;
    }

    // ───────────── katalog (selalu live dari DB) ─────────────

    private function events(int $v): array
    {
        $now = now();
        $all = Event::orderBy('start_time', 'asc')->get();
        $avail = $all->filter(fn ($e) => EventSchedule::status($e->start_time, $e->end_time, $now) !== EventSchedule::FINISHED)->values();

        if ($avail->isEmpty()) {
            $out = ["Saat ini **belum ada webinar yang akan datang maupun sedang berlangsung**. 🙏 Semua webinar sebelumnya sudah selesai dan pendaftarannya ditutup.\n\n"];
            $finished = $all->filter(fn ($e) => EventSchedule::status($e->start_time, $e->end_time, $now) === EventSchedule::FINISHED)
                ->sortByDesc(fn ($e) => $e->end_time ?? $e->start_time)->take(3);
            if ($finished->isNotEmpty()) {
                $out[] = "Webinar terakhir yang sudah terselenggara:\n";
                foreach ($finished as $e) {
                    $out[] = '- ' . $this->t($e->title) . ' — selesai ' . EventSchedule::format($e->end_time ?? $e->start_time, false) . "\n";
                }
                $out[] = "\n";
            }
            $out[] = "Sambil menunggu jadwal baru, Anda bisa melihat [kursus online](/courses) atau [e-product](/e-products), dan pantau [halaman webinar](/events) secara berkala.\n";

            return $out;
        }

        $counts = Registration::whereIn('event_id', $avail->pluck('id'))->whereIn('status', ['verified', 'pending'])
            ->selectRaw('event_id, COUNT(*) as total')->groupBy('event_id')->pluck('total', 'event_id');

        $n = $avail->count();
        $lead = [
            "Ada **{$n} webinar** yang masih bisa Anda ikuti saat ini 🎉",
            "Berikut **{$n} webinar** yang tersedia sekarang 📅",
            "Kabar baik, ada **{$n} webinar** yang sedang dibuka 🙌",
        ][$v];
        $out = ["{$lead} — sisa kuota dihitung real time:\n\n"];

        foreach ($avail->take(self::MAX_LIST) as $e) {
            $reg = (int) ($counts[$e->id] ?? 0);
            $rem = $e->quota === null ? null : max(0, (int) $e->quota - $reg);
            $status = EventSchedule::status($e->start_time, $e->end_time, $now);
            $when = $e->start_time ? EventSchedule::format($e->start_time) . ' WIB' : 'jadwal menyusul';
            $price = $this->rupiah((int) $e->basic_price);
            $title = $this->t($e->title);

            $out[] = "**[{$title}](/events/{$e->slug})**" . ($status === EventSchedule::ONGOING ? ' · _sedang berlangsung_' : '') . "\n";
            $out[] = "⏰ {$when} · 💰 {$price} · 👥 " . ($rem === null ? 'kuota tanpa batas' : ($rem === 0 ? '**kuota penuh**' : "sisa **{$rem}** kursi")) . "\n\n";
            $out[] = $this->card([
                'type' => 'event', 'title' => $e->title,
                'subtitle' => 'Sisa kuota: ' . ($rem === null ? 'tanpa batas' : "{$rem} kursi") . " | Biaya: {$price}",
                'badge' => ['label' => $rem === null ? 'Terbuka' : ($rem === 0 ? 'Penuh' : "{$rem} Slot"), 'color' => ($rem !== null && $rem <= 10) ? 'red' : 'blue'],
                'detail' => $e->venue ?: 'Online', 'link' => "/events/{$e->slug}", 'icon' => 'calendar',
                'variant' => 'catalog', 'image' => CatalogCards::image($e->image),
            ]);
        }
        if ($n > self::MAX_LIST) {
            $out[] = "\n…dan " . ($n - self::MAX_LIST) . " webinar lainnya di [halaman webinar](/events).\n";
        }
        $out[] = "\nMau saya bantu pilihkan yang paling cocok, atau ada pertanyaan soal pendaftarannya?\n";

        return $out;
    }

    private function courses(int $v): ?array
    {
        $total = Course::where('is_published', true)->count();
        if ($total === 0) {
            return ["Saat ini belum ada kursus online yang dipublikasikan. 🙏 Silakan cek lagi nanti di [halaman kursus](/courses), atau lihat [webinar](/events) dan [e-product](/e-products) kami.\n"];
        }
        $courses = Course::where('is_published', true)->with('category')->orderByDesc('id')->limit(self::MAX_LIST)->get();
        $lead = [
            "Ada **{$total} kursus online** di Amania 🎓",
            "Berikut kursus online yang tersedia (**{$total}** kursus) 📚",
            "Kami punya **{$total} kursus online** yang bisa Anda pelajari 🎓",
        ][$v];
        $out = ["{$lead}, semuanya termasuk e-sertifikat:\n\n"];
        foreach ($courses as $c) {
            $price = $this->rupiah((int) $c->price);
            $cat = $this->t($c->category?->name ?? 'Umum');
            $lvl = ucfirst((string) ($c->level ?: 'Semua level'));
            $out[] = "**[" . $this->t($c->title) . "](/courses/{$c->slug})**\n🎯 {$lvl} · 📂 {$cat} · 💰 {$price}\n\n";
            $out[] = $this->card([
                'type' => 'course', 'title' => $c->title, 'subtitle' => "Level: {$lvl} | {$cat}",
                'badge' => ['label' => $price, 'color' => 'green'], 'detail' => 'Bersertifikat Resmi', 'link' => "/courses/{$c->slug}", 'icon' => 'course',
                'variant' => 'catalog', 'image' => CatalogCards::image($c->thumbnail),
            ]);
        }
        if ($total > self::MAX_LIST) {
            $out[] = "\n…dan " . ($total - self::MAX_LIST) . " kursus lainnya di [halaman kursus](/courses).\n";
        }
        $out[] = "\nBingung memilih? Ceritakan tujuan belajar Anda, nanti saya bantu rekomendasikan. 😊\n";

        return $out;
    }

    private function eproducts(int $v): ?array
    {
        $total = EProduct::where('is_published', true)->count();
        if ($total === 0) {
            return ["Saat ini belum ada e-product yang dipublikasikan. 🙏 Silakan cek lagi nanti di [halaman e-product](/e-products), atau lihat [webinar](/events) dan [kursus](/courses) kami.\n"];
        }
        $items = EProduct::where('is_published', true)->with('category')->orderByDesc('id')->limit(self::MAX_LIST)->get();
        $lead = [
            "Berikut **{$total} e-product** yang tersedia 📦",
            "Ada **{$total} modul e-product** yang bisa Anda miliki 📦",
            "Ini koleksi **{$total} e-product** kami 📚",
        ][$v];
        $out = ["{$lead} — sekali beli, akses selamanya:\n\n"];
        foreach ($items as $p) {
            $price = $this->rupiah((int) $p->price);
            $cat = $this->t($p->category?->name ?? 'Digital');
            $out[] = "**[" . $this->t($p->title) . "](/e-products/{$p->slug})**\n📂 {$cat} · 💰 {$price}\n\n";
            $out[] = $this->card([
                'type' => 'eproduct', 'title' => $p->title, 'subtitle' => "Kategori: {$cat}",
                'badge' => ['label' => $price, 'color' => 'violet'], 'detail' => 'Akses Selamanya', 'link' => "/e-products/{$p->slug}", 'icon' => 'package',
                'variant' => 'catalog', 'image' => CatalogCards::image($p->cover_image),
            ]);
        }
        if ($total > self::MAX_LIST) {
            $out[] = "\n…dan " . ($total - self::MAX_LIST) . " e-product lainnya di [halaman e-product](/e-products).\n";
        }
        $out[] = "\nAda kebutuhan tertentu? Beri tahu saya, nanti saya bantu pilihkan. 😊\n";

        return $out;
    }

    // ───────────── FAQ persis ─────────────

    private function faq(RouteDecision $d, int $v): ?array
    {
        $faq = $d->entities['faq'] ?? null;
        if (!$faq || trim((string) ($faq['content'] ?? '')) === '') {
            return null;
        }
        $lead = ['Baik, ini jawabannya:', 'Tentu, berikut informasinya:', 'Siap, ini penjelasannya:'][$v];

        return [
            "{$lead}\n\n",
            trim((string) $faq['content']) . "\n\n",
            "Masih ada yang ingin ditanyakan? Saya siap membantu. 😊\n",
        ];
    }
}
