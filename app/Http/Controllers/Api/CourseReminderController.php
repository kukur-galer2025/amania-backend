<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;

class CourseReminderController extends Controller
{
    /** GET /reminders/unsubscribe/{user} (URL bertanda tangan dari email pengingat). */
    public function unsubscribe(int $user)
    {
        DB::table('users')->where('id', $user)->update(['course_reminders_opt_out' => true]);
        $home = rtrim((string) env('FRONTEND_URL', config('app.url')), '/');

        return response(<<<HTML
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Pengingat dihentikan · Amania</title></head>
<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f4f1ea;font-family:Arial,Helvetica,sans-serif;color:#1f2a44;padding:24px;">
<div style="max-width:420px;background:#fff;border:1px solid #e6e0d4;border-radius:14px;padding:28px;text-align:center;">
<div style="font-size:20px;font-weight:bold;color:#0f1b3d;">Pengingat kursus dihentikan</div>
<p style="font-size:14px;line-height:1.6;color:#4b5563;">Anda tidak akan menerima email pengingat kursus lagi. Email transaksi dan sertifikat tetap dikirim seperti biasa.</p>
<a href="{$home}" style="display:inline-block;margin-top:8px;background:#0f1b3d;color:#fff;text-decoration:none;font-weight:bold;font-size:14px;padding:10px 20px;border-radius:10px;">Kembali ke Amania</a>
</div></body></html>
HTML);
    }
}
