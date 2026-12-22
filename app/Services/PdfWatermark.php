<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;

/**
 * Watermark identitas pembeli pada PDF produk digital.
 *
 * Setiap halaman diberi:
 *  - teks diagonal samar berisi nama & email pembeli di tengah halaman,
 *  - baris lisensi kecil di kaki halaman (nama, email, nomor referensi, tanggal unduh).
 * Identitas juga ditulis ke metadata PDF. Bila berkas tersebar, asal unduhannya
 * bisa dilacak; ini membuat orang enggan membagikannya.
 *
 * PDF yang tidak bisa dibaca (mis. terenkripsi) dikembalikan null, sehingga
 * pemanggil bisa mengirim berkas asli.
 */
class PdfWatermark
{
    /**
     * @return string|null Path berkas sementara hasil watermark (hapus setelah dikirim), atau null bila gagal.
     */
    public static function stamp(string $sourcePath, array $who): ?string
    {
        $result = self::stampFile($sourcePath, $who, $error);
        if ($result) return $result;

        // Parser gratis FPDI tidak mendukung sebagian PDF modern (object stream terkompresi).
        // Bila qpdf / Ghostscript tersedia di server, tulis ulang PDF ke format klasik lalu coba lagi.
        $normalized = self::normalize($sourcePath);
        if ($normalized) {
            $result = self::stampFile($normalized, $who, $error);
            @unlink($normalized);
            if ($result) return $result;
        }

        Log::warning('PdfWatermark gagal untuk ' . basename($sourcePath) . ': ' . $error);
        return null;
    }

    /**
     * Potongan pratinjau: halaman 1..$maxPages saja, diberi label "PRATINJAU".
     * Hasil disimpan di storage/app/private/previews (tidak publik) dan dipakai ulang
     * selama berkas sumber tidak berubah.
     *
     * @return array{path:string,pages:int,total:int}|null
     */
    public static function preview(string $sourcePath, int $maxPages, string $cacheKey): ?array
    {
        $dir = storage_path('app/private/previews');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $base = $dir . DIRECTORY_SEPARATOR . $cacheKey . '-' . filemtime($sourcePath) . '-' . $maxPages;

        if (is_file($base . '.pdf') && is_file($base . '.json')) {
            $meta = json_decode((string) file_get_contents($base . '.json'), true);
            if (is_array($meta)) return ['path' => $base . '.pdf'] + $meta;
        }

        $meta = self::extractPages($sourcePath, $maxPages, $base . '.pdf', $error);
        if (!$meta) {
            $normalized = self::normalize($sourcePath);
            if ($normalized) {
                $meta = self::extractPages($normalized, $maxPages, $base . '.pdf', $error);
                @unlink($normalized);
            }
        }
        if (!$meta) {
            Log::info('Pratinjau PDF tidak bisa dibuat untuk ' . basename($sourcePath) . ': ' . $error);
            return null;
        }

        // Bersihkan cache lama untuk materi yang sama.
        foreach (glob($dir . DIRECTORY_SEPARATOR . $cacheKey . '-*') ?: [] as $old) {
            if (strpos($old, $base) !== 0) @unlink($old);
        }
        file_put_contents($base . '.json', json_encode($meta));
        return ['path' => $base . '.pdf'] + $meta;
    }

    private static function extractPages(string $sourcePath, int $maxPages, string $dest, ?string &$error = null): ?array
    {
        try {
            $pdf = new WatermarkedPdf();
            $pdf->SetAutoPageBreak(false);
            $total = $pdf->setSourceFile($sourcePath);
            $pages = min($total, $maxPages);

            for ($i = 1; $i <= $pages; $i++) {
                $tpl = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($tpl);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl, 0, 0, $size['width'], $size['height']);

                $w = $size['width'];
                $h = $size['height'];
                $label = 'PRATINJAU - amania.id';
                $fontSize = max(18, min(48, min($w, $h) / 6));
                $pdf->SetFont('Helvetica', 'B', $fontSize);
                $pdf->SetTextColor(15, 27, 61);
                $pdf->SetAlpha(0.07);
                $pdf->Rotate(rad2deg(atan2($h, $w)), $w / 2, $h / 2);
                $pdf->Text($w / 2 - $pdf->GetStringWidth($label) / 2, $h / 2 + $fontSize * 0.13, $label);
                $pdf->Rotate(0);
                $pdf->SetAlpha(1);
            }

            $pdf->SetCreator('Amania', true);
            $pdf->SetTitle('Pratinjau', true);
            $pdf->Output('F', $dest);
            return ['pages' => $pages, 'total' => $total];
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            @unlink($dest);
            return null;
        }
    }

    private static function normalize(string $sourcePath): ?string
    {
        if (!function_exists('exec')) return null;
        $out = tempnam(sys_get_temp_dir(), 'amn-norm-');
        $in = escapeshellarg($sourcePath);
        $dst = escapeshellarg($out);
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';

        $commands = [
            "qpdf --object-streams=disable --decrypt $in $dst",
            "gs -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -sOutputFile=$dst $in",
        ];
        foreach ($commands as $cmd) {
            @exec($cmd . " 2>$null", $lines, $code);
            // qpdf memberi kode 3 untuk "berhasil dengan peringatan".
            if (in_array($code, [0, 3], true) && is_file($out) && filesize($out) > 0) return $out;
        }
        @unlink($out);
        return null;
    }

    private static function stampFile(string $sourcePath, array $who, ?string &$error = null): ?string
    {
        try {
            $pdf = new WatermarkedPdf();
            $pdf->SetAutoPageBreak(false);
            $pages = $pdf->setSourceFile($sourcePath);

            $name  = self::latin1($who['name'] ?? 'Pembeli');
            $email = self::latin1($who['email'] ?? '');
            $ref   = self::latin1($who['ref'] ?? '');
            $date  = now()->timezone('Asia/Jakarta')->format('d/m/Y H:i');

            $diagonal = trim($name . ($email ? '  ·  ' . $email : ''));
            $diagonal = self::latin1(str_replace('·', '-', $diagonal));
            $footer = 'Lisensi pribadi untuk ' . $name . ($email ? ' (' . $email . ')' : '')
                . ($ref ? ' - Ref ' . $ref : '') . ' - Diunduh ' . $date . ' WIB - Dilarang menyebarluaskan. amania.id';

            for ($i = 1; $i <= $pages; $i++) {
                $tpl = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($tpl);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl, 0, 0, $size['width'], $size['height']);

                $w = $size['width'];
                $h = $size['height'];
                $short = min($w, $h);

                // Teks diagonal samar di tengah halaman.
                $fontSize = max(14, min(34, $short / 9));
                $pdf->SetFont('Helvetica', 'B', $fontSize);
                $pdf->SetTextColor(15, 27, 61);
                $pdf->SetAlpha(0.1);
                $angle = rad2deg(atan2($h, $w));
                $textW = $pdf->GetStringWidth($diagonal);
                $cx = $w / 2;
                $cy = $h / 2;
                $pdf->Rotate($angle, $cx, $cy);
                $pdf->Text($cx - $textW / 2, $cy + $fontSize * 0.13, $diagonal);
                $pdf->Rotate(0);

                // Baris lisensi di kaki halaman.
                $pdf->SetAlpha(0.75);
                $foot = max(5.5, min(7.5, $short / 30));
                $pdf->SetFont('Helvetica', '', $foot);
                $pdf->SetTextColor(90, 98, 120);
                $line = $footer;
                while ($pdf->GetStringWidth($line) > $w - 12 && strlen($line) > 20) {
                    $line = substr($line, 0, -4) . '...';
                }
                $pdf->Text(($w - $pdf->GetStringWidth($line)) / 2, $h - 4, $line);
                $pdf->SetAlpha(1);
            }

            $pdf->SetCreator('Amania', true);
            $pdf->SetSubject('Lisensi pribadi: ' . ($who['name'] ?? '') . ' <' . ($who['email'] ?? '') . '>', true);
            $pdf->SetKeywords('amania; buyer:' . ($who['user_id'] ?? '') . '; ref:' . ($who['ref'] ?? ''), true);

            $out = tempnam(sys_get_temp_dir(), 'amn-wm-');
            $pdf->Output('F', $out);
            return $out;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            if (isset($out) && is_file($out)) @unlink($out);
            return null;
        }
    }

    /** FPDF memakai Windows-1252; huruf di luar itu diganti padanan terdekat. */
    private static function latin1(string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $converted;
    }
}

/**
 * FPDI + dukungan transparansi (ExtGState) dan rotasi teks.
 * Diadaptasi dari skrip FPDF "Transparency" dan "Rotations" (domain publik).
 */
class WatermarkedPdf extends Fpdi
{
    protected array $extgstates = [];
    protected float $angle = 0;

    public function SetAlpha(float $alpha, string $bm = 'Normal'): void
    {
        $gs = $this->AddExtGState(['ca' => $alpha, 'CA' => $alpha, 'BM' => '/' . $bm]);
        $this->SetExtGState($gs);
    }

    protected function AddExtGState(array $parms): int
    {
        $n = count($this->extgstates) + 1;
        $this->extgstates[$n]['parms'] = $parms;
        return $n;
    }

    protected function SetExtGState(int $gs): void
    {
        $this->_out(sprintf('/GS%d gs', $gs));
    }

    public function Rotate(float $angle, float $x = -1, float $y = -1): void
    {
        if ($x == -1) $x = $this->x;
        if ($y == -1) $y = $this->y;
        if ($this->angle != 0) $this->_out('Q');
        $this->angle = $angle;
        if ($angle != 0) {
            $a = deg2rad($angle);
            $c = cos($a);
            $s = sin($a);
            $cx = $x * $this->k;
            $cy = ($this->h - $y) * $this->k;
            $this->_out(sprintf('q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm', $c, $s, -$s, $c, $cx, $cy, -$cx, -$cy));
        }
    }

    protected function _endpage(): void
    {
        if ($this->angle != 0) {
            $this->angle = 0;
            $this->_out('Q');
        }
        parent::_endpage();
    }

    protected function _enddoc(): void
    {
        if (!empty($this->extgstates) && $this->PDFVersion < '1.4') $this->PDFVersion = '1.4';
        parent::_enddoc();
    }

    protected function _putextgstates(): void
    {
        foreach ($this->extgstates as $i => $gs) {
            $this->_newobj();
            $this->extgstates[$i]['n'] = $this->n;
            $this->_put('<</Type /ExtGState');
            foreach ($gs['parms'] as $k => $v) {
                $this->_put('/' . $k . ' ' . (is_string($v) ? $v : sprintf('%.3F', $v)));
            }
            $this->_put('>>');
            $this->_put('endobj');
        }
    }

    protected function _putresourcedict(): void
    {
        parent::_putresourcedict();
        $this->_put('/ExtGState <<');
        foreach ($this->extgstates as $k => $gs) {
            $this->_put('/GS' . $k . ' ' . $gs['n'] . ' 0 R');
        }
        $this->_put('>>');
    }

    protected function _putresources(): void
    {
        $this->_putextgstates();
        parent::_putresources();
    }
}
