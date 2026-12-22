<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>{{ $kind }} · {{ $name }}</title>
<style>
    @page { margin: 0; size: a4 landscape; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { font-family: 'DejaVu Sans', sans-serif; color: #1f2a44; background: #f7f3ea; }

    .page { position: relative; width: 297mm; height: 210mm; overflow: hidden; }
    .frame { position: absolute; top: 9mm; left: 9mm; right: 9mm; bottom: 9mm; border: 1.2mm solid #0f1b3d; }
    .frame-inner { position: absolute; top: 12mm; left: 12mm; right: 12mm; bottom: 12mm; border: 0.3mm solid #d9a441; }
    .band { position: absolute; top: 9mm; bottom: 9mm; left: 9mm; width: 9mm; background: #0f1b3d; }
    .band-accent { position: absolute; top: 9mm; bottom: 9mm; left: 18mm; width: 1.2mm; background: #f59e0b; }

    .content { position: absolute; top: 24mm; left: 36mm; right: 24mm; bottom: 22mm; }

    .logo { height: 13mm; }
    .kind { position: absolute; top: 3mm; right: 0; font-size: 8.5pt; letter-spacing: 2.5pt; text-transform: uppercase; color: #b7791f; font-weight: bold; }

    .heading { margin-top: 10mm; font-family: 'DejaVu Serif', serif; font-size: 34pt; font-weight: bold; letter-spacing: 3pt; text-transform: uppercase; color: #0f1b3d; }
    .rule { margin-top: 3mm; width: 22mm; height: 0.8mm; background: #f59e0b; }

    .intro { margin-top: 8mm; font-size: 10.5pt; color: #5b6478; }
    .name { margin-top: 2mm; font-family: 'DejaVu Serif', serif; font-size: 27pt; font-weight: bold; color: #0f1b3d; line-height: 1.15; }
    .role { margin-top: 5mm; font-size: 10.5pt; color: #5b6478; }
    .title { margin-top: 2mm; font-family: 'DejaVu Serif', serif; font-size: 15.5pt; font-style: italic; color: #1f2a44; line-height: 1.3; max-width: 190mm; }
    .details { margin-top: 4mm; font-size: 9.5pt; color: #5b6478; }
    .details span.sep { color: #d9a441; padding: 0 2mm; }

    .footer { position: absolute; left: 36mm; right: 24mm; top: 155mm; }
    .footer table { width: 100%; border-collapse: collapse; }
    .footer td { vertical-align: bottom; }
    .sign-line { width: 58mm; border-top: 0.3mm solid #1f2a44; padding-top: 1.5mm; font-size: 9pt; }
    .sign-name { font-family: 'DejaVu Serif', serif; font-size: 11pt; font-weight: bold; color: #0f1b3d; margin-bottom: 1.5mm; }
    .muted { color: #7a8296; font-size: 8pt; }
    .qr-box { text-align: right; }
    .qr-box img { width: 25mm; height: 25mm; }
    .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 9pt; font-weight: bold; color: #0f1b3d; letter-spacing: 0.6pt; }
</style>
</head>
<body>
<div class="page">
    <div class="frame"></div>
    <div class="frame-inner"></div>
    <div class="band"></div>
    <div class="band-accent"></div>

    <div class="content">
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="Amania">
        @else
            <div style="font-family: 'DejaVu Serif', serif; font-size: 18pt; font-weight: bold; color: #0f1b3d;">amania</div>
        @endif
        <div class="kind">{{ $kind }}</div>

        <div class="heading">{{ $heading }}</div>
        <div class="rule"></div>

        <div class="intro">{{ $intro }}</div>
        @php($nl = mb_strlen($name))
        <div class="name" style="font-size: {{ $nl <= 28 ? 27 : ($nl <= 44 ? 22 : 18) }}pt;">{{ $name }}</div>

        <div class="role">{{ $role }}</div>
        @php($tl = mb_strlen($title))
        <div class="title" style="font-size: {{ $tl <= 70 ? 15.5 : ($tl <= 120 ? 13.5 : 12) }}pt;">{{ $title }}</div>
        @if (!empty($details))
            <div class="details">
                @foreach ($details as $i => $d)@if ($i > 0)<span class="sep">·</span>@endif{{ $d }}@endforeach
            </div>
        @endif
    </div>

    <div class="footer">
            <table>
                <tr>
                    <td>
                        <div class="sign-name">Amania</div>
                        <div class="sign-line">
                            Platform belajar Amania<br>
                            <span class="muted">Diterbitkan {{ $issued_label }}</span>
                        </div>
                    </td>
                    <td class="qr-box">
                        <table style="width: auto; margin-left: auto;">
                            <tr>
                                <td style="text-align: right; padding-right: 4mm; vertical-align: middle;">
                                    <div class="muted">Nomor sertifikat</div>
                                    <div class="code">{{ $code }}</div>
                                    <div class="muted" style="margin-top: 2mm;">Pindai QR atau buka<br>{{ $verify_label }}<br>untuk memeriksa keaslian.</div>
                                </td>
                                <td style="vertical-align: middle;"><img src="{{ $qr }}" alt="QR verifikasi"></td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
    </div>
</div>
</body>
</html>
