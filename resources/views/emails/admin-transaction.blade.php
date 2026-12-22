@php($rp = fn ($n) => 'Rp' . number_format((int) $n, 0, ',', '.'))
<!DOCTYPE html>
<html lang="id">
<body style="margin:0;padding:24px 12px;background:#f4f1ea;font-family:Arial,Helvetica,sans-serif;color:#1f2a44;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e6e0d4;">
    <tr>
        <td style="background:#0f1b3d;padding:18px 24px;">
            <span style="color:#f59e0b;font-size:11px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;">Transaksi baru</span>
            <div style="color:#ffffff;font-size:20px;font-weight:bold;margin-top:4px;">{{ $tx['type'] }}</div>
        </td>
    </tr>
    <tr>
        <td style="padding:22px 24px 6px;">
            <div style="font-size:13px;color:#6b7280;">Total dibayar</div>
            <div style="font-size:28px;font-weight:bold;color:#0f1b3d;">{{ $tx['amount'] > 0 ? $rp($tx['amount']) : 'Gratis' }}</div>
            @if ($tx['status'])
                <div style="display:inline-block;margin-top:6px;padding:3px 10px;border-radius:999px;background:#ecfdf5;color:#047857;font-size:12px;font-weight:bold;">{{ $tx['status'] }}</div>
            @endif
        </td>
    </tr>
    <tr>
        <td style="padding:12px 24px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">
                @foreach ([
                    'Pembeli' => $tx['customer_name'],
                    'Email' => $tx['customer_email'],
                    'No. referensi' => $tx['reference'],
                    'Metode' => $tx['method'],
                    'Voucher' => $tx['voucher'] ? $tx['voucher'] . ($tx['discount'] ? ' (−' . $rp($tx['discount']) . ')' : '') : null,
                    'Waktu' => $tx['time'],
                ] as $label => $value)
                    @if ($value)
                        <tr>
                            <td style="padding:7px 0;color:#6b7280;width:130px;vertical-align:top;border-bottom:1px solid #f1ede4;">{{ $label }}</td>
                            <td style="padding:7px 0;font-weight:bold;border-bottom:1px solid #f1ede4;word-break:break-word;">{{ $value }}</td>
                        </tr>
                    @endif
                @endforeach
            </table>
        </td>
    </tr>
    <tr>
        <td style="padding:8px 24px 4px;">
            <div style="font-size:12px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase;color:#b7791f;margin-bottom:6px;">Item</div>
            @foreach ($tx['items'] as $item)
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">
                    <tr>
                        <td style="padding:6px 0;">{{ $item['name'] }}</td>
                        <td style="padding:6px 0;text-align:right;white-space:nowrap;color:#374151;">{{ !empty($item['price']) ? $rp($item['price']) : 'Gratis' }}</td>
                    </tr>
                </table>
            @endforeach
        </td>
    </tr>
    <tr>
        <td style="padding:16px 24px 24px;">
            @if ($tx['proof_url'])
                <p style="margin:0 0 12px;font-size:13px;color:#374151;">Bukti pembayaran terlampir di email ini. Pesanan sudah aktif otomatis; cocokkan dengan mutasi rekening/QRIS.</p>
            @endif
            @if ($tx['admin_link'])
                <a href="{{ $tx['admin_link'] }}" style="display:inline-block;background:#0f1b3d;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;padding:11px 20px;border-radius:10px;">Buka di panel admin</a>
            @endif
        </td>
    </tr>
</table>
<p style="text-align:center;font-size:11px;color:#9ca3af;margin-top:14px;">Email otomatis dari amania.id</p>
</body>
</html>
