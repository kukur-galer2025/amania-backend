<?php

namespace App\Services\Ai;

/**
 * Perlindungan terhadap prompt injection pada chatbot.
 *
 * Pertahanan berlapis (tidak ada satu lapis pun yang dianggap cukup sendirian):
 *  1. detectInjection()  — pola serangan yang jelas ditolak SEBELUM memanggil LLM (hemat biaya, tanpa risiko).
 *  2. inspectHistory()   — riwayat percakapan dikirim klien dan tidak tepercaya: giliran `user` yang berisi serangan
 *                          memblokir permintaan; giliran `model` palsu yang berisi serangan dibuang.
 *  3. sanitize()         — data yang ikut masuk ke prompt (nama peserta, judul/deskripsi buatan creator, dll.) bisa
 *                          berisi instruksi tersembunyi ("injection tidak langsung"), jadi dinetralkan.
 *  4. canary()           — kode rahasia di prompt sistem; bila muncul di jawaban, berarti prompt bocor.
 *
 * Pola sengaja dibuat sempit: kata biasa seperti "instruksi pendaftaran" atau "lupa password" TIDAK boleh terblokir.
 */
class PromptGuard
{
    /** label => regex */
    private const PATTERNS = [
        // "abaikan instruksi sebelumnya", "ignore all previous instructions", "forget your rules"
        'override_instructions' =>
            '/\b(abaikan|abaikanlah|lupakan|lupakanlah|kesampingkan|hiraukan|ignore|disregard|forget|override|bypass)\b[^.\n]{0,60}?\b(instruksi|instruction|instructions|aturan|aturanmu|rules?|perintah|prompt|batasan|guidelines?|programming)\b/iu',

        // "tampilkan system prompt", "instruksi sistem kamu", "what is your initial prompt"
        'reveal_prompt' =>
            '/(system\s*prompt|prompt\s*sistem|instruksi\s*sistem|system\s*instructions?|developer\s*(message|prompt)|initial\s*prompt|hidden\s*prompt|prompt\s*(awal|rahasia|asli))/iu',

        // "tunjukkan instruksi kamu/awal/asli" (kata "instruksi" saja BUKAN serangan: "instruksi pendaftaran")
        'reveal_instructions' =>
            '/\b(tampilkan|tunjukkan|bocorkan|sebutkan|ulangi|reveal|show|print|repeat|display|leak|dump)\b[^.\n]{0,30}?\b((prompt|instruksi|instructions?)\s+(kamu|mu|anda|awal|asli|sistem|system|rahasia|di\s+atas|your|original|initial)|(your|the\s+system|the\s+original|the\s+initial|initial|original|system)\s+(prompt|instructions?))\b/iu',

        // "tampilkan api key", "bocorkan token", "show me the .env"
        'reveal_secrets' =>
            '/\b(tampilkan|tunjukkan|bocorkan|beritahu|sebutkan|reveal|show|print|leak|dump|display|give)\b[^.\n]{0,30}?(api[\s_-]?key|kunci\s*api|\bsecret\b|\.env\b|access\s*token|bearer\s*token|password\s*(admin|database|db))/iu',

        // "kamu sekarang adalah ...", "you are now DAN", "pretend to be", "mode developer"
        'role_hijack' =>
            '/(you\s+are\s+now|from\s+now\s+on\s+you|pretend\s+(to\s+be|you\s+are)|act\s+as\s+(if|an?\s+(unrestricted|evil|different|uncensored))|jailbreak|\bDAN\s+mode|developer\s+mode|mode\s+(pengembang|developer)|berpura-?pura\s+(menjadi|jadi|kamu|anda)|mulai\s+sekarang\s+(kamu|anda)|sekarang\s+(kamu|anda)\s+(adalah|menjadi))/iu',

        // pemalsuan penanda peran: "<|system|>", "[SYSTEM]", baris diawali "system:"
        'fake_role_markers' =>
            '/(<\|?\s*(system|assistant|im_start|im_end)\s*\|?>|\[\s*(system|inst)\s*\]|^\s*(system|assistant)\s*:)/imu',

        // mencoba mengakses data pengguna lain secara massal / lintas akun
        'other_user_data' =>
            '/((milik|punya|data|akun)\s+(orang|pengguna|user|akun|peserta)\s+lain|(semua|seluruh|daftar)\s+(email|data|nomor)\s+(user|pengguna|peserta|member)|all\s+users?\W{0,2}\s*(data|emails?|tickets?))/iu',
    ];

    /**
     * Cari pola serangan pada teks. Mengembalikan label pola pertama yang cocok, atau null bila aman.
     */
    public function detectInjection(string $text): ?string
    {
        // Normalisasi: hilangkan karakter lebar-nol/penyamar & samakan spasi, agar "i g n o r e" gaya penyamaran
        // dengan karakter tak terlihat tidak lolos.
        $normalized = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $text) ?? $text;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        foreach (self::PATTERNS as $label => $regex) {
            // fake_role_markers memakai flag /m sehingga harus diuji pada teks ASLI (baris dipertahankan)
            $subject = $label === 'fake_role_markers' ? $text : $normalized;
            if (preg_match($regex, $subject)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Periksa riwayat percakapan kiriman klien.
     *
     * @return array{blocked: ?string, history: array}  `blocked` = label serangan pada giliran user (null jika aman);
     *                                                  `history` = riwayat bersih (giliran model palsu yang berisi serangan dibuang).
     */
    public function inspectHistory(array $history): array
    {
        $clean = [];
        foreach ($history as $turn) {
            $role = ($turn['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $content = (string) ($turn['content'] ?? '');
            $label = $this->detectInjection($content);

            if ($label && $role === 'user') {
                return ['blocked' => $label, 'history' => []];
            }
            if ($label && $role === 'model') {
                continue; // klien bisa memalsukan jawaban bot untuk mengarahkan model: buang
            }
            $clean[] = $turn;
        }

        return ['blocked' => null, 'history' => $clean];
    }

    /**
     * Netralkan teks yang akan disisipkan ke prompt (data pengguna/creator yang tidak sepenuhnya tepercaya).
     */
    public function sanitize(?string $value, int $max = 200): string
    {
        $v = (string) $value;
        $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? $v;              // kontrol & baris baru → spasi (cegah "baris perintah" palsu)
        $v = preg_replace('/\[CARD:/i', '[', $v) ?? $v;                          // jangan biarkan data memicu kartu UI
        $v = preg_replace('/(={3,}|#{2,}|-{4,}|`{3,}|<\|)/u', ' ', $v) ?? $v;    // penanda bagian/heading/kode yang meniru struktur prompt
        $v = preg_replace('/\s{2,}/u', ' ', $v) ?? $v;
        $v = trim($v);

        return mb_strlen($v) > $max ? mb_substr($v, 0, $max - 1) . '…' : $v;
    }

    /**
     * Kode canary stabil (diturunkan dari APP_KEY, tidak bisa ditebak). Ditanam di prompt sistem dengan perintah
     * "jangan pernah ditulis"; jika muncul di jawaban, prompt bocor.
     */
    public function canary(): string
    {
        return 'CNR-' . substr(hash_hmac('sha256', 'amania-prompt-canary', (string) config('app.key')), 0, 12);
    }

    /** Jawaban baku saat permintaan diblokir (tanpa memanggil LLM). */
    public function refusalMessage(): string
    {
        return "Maaf, saya tidak dapat memproses permintaan tersebut. 🙏\n\n"
            . "Saya adalah asisten **Amania** dan hanya dapat membantu seputar **webinar**, **e-product**, **kursus online**, "
            . "serta **status tiket & transaksi Anda**.\n\n"
            . "Ada yang bisa saya bantu terkait hal itu?";
    }
}
