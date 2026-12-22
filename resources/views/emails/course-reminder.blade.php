<!DOCTYPE html>
<html lang="id">
<body style="margin:0;padding:24px 12px;background:#f4f1ea;font-family:Arial,Helvetica,sans-serif;color:#1f2a44;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e6e0d4;">
    <tr>
        <td style="background:#0f1b3d;padding:18px 24px;">
            <span style="color:#f59e0b;font-size:11px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;">Lanjutkan belajar</span>
            <div style="color:#ffffff;font-size:20px;font-weight:bold;margin-top:4px;line-height:1.35;">{{ $r['course_title'] }}</div>
        </td>
    </tr>
    <tr>
        <td style="padding:22px 24px 8px;font-size:15px;line-height:1.6;">
            Halo {{ $r['name'] }},<br><br>
            @if ($r['percent'] >= 50)
                Anda sudah menyelesaikan <b>{{ $r['completed'] }} dari {{ $r['total'] }} materi</b>. Tinggal sedikit lagi menuju sertifikat — sisihkan 15 menit hari ini untuk melanjutkan.
            @elseif ($r['completed'] > 0)
                Anda sudah menyelesaikan <b>{{ $r['completed'] }} dari {{ $r['total'] }} materi</b>. Awal yang baik — lanjutkan satu materi lagi hari ini, cukup 15 menit.
            @else
                Kursus ini sudah menunggu Anda. Mulai dari materi pertama, cukup 15 menit hari ini.
            @endif
        </td>
    </tr>
    <tr>
        <td style="padding:6px 24px 4px;">
            <div style="font-size:12px;color:#6b7280;margin-bottom:6px;">Progres {{ $r['percent'] }}%</div>
            <div style="height:8px;border-radius:99px;background:#efeae0;overflow:hidden;">
                <div style="height:8px;width:{{ max(3, $r['percent']) }}%;background:#f59e0b;border-radius:99px;"></div>
            </div>
        </td>
    </tr>
    @if ($r['next_lesson'])
        <tr>
            <td style="padding:16px 24px 4px;">
                <div style="border:1px solid #e6e0d4;border-radius:10px;padding:12px 14px;">
                    <div style="font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:1.5px;">Materi berikutnya</div>
                    <div style="font-size:15px;font-weight:bold;margin-top:3px;">{{ $r['next_lesson'] }}</div>
                </div>
            </td>
        </tr>
    @endif
    <tr>
        <td style="padding:20px 24px 26px;">
            <a href="{{ $r['learn_url'] }}" style="display:inline-block;background:#0f1b3d;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;padding:12px 22px;border-radius:10px;">Lanjutkan kursus →</a>
        </td>
    </tr>
    <tr>
        <td style="padding:14px 24px 18px;border-top:1px solid #f1ede4;font-size:12px;color:#8a8f9c;line-height:1.6;">
            Email ini dikirim karena Anda terdaftar di kursus Amania dan belum aktif beberapa hari.
            <a href="{{ $r['unsubscribe_url'] }}" style="color:#8a8f9c;">Berhenti menerima pengingat kursus</a>.
        </td>
    </tr>
</table>
</body>
</html>
