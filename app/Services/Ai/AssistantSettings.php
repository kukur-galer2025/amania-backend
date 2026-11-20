<?php

namespace App\Services\Ai;

use App\Models\AiSetting;

/**
 * Akses pengaturan chatbot (AI Assistant > Pengaturan) + info kontak Customer Service turunannya.
 */
class AssistantSettings
{
    /**
     * Pengaturan dibaca sekali per REQUEST (dimemo di atribut request), bukan di properti objek:
     * instance bisa dipakai ulang antar-request (Octane/worker berumur panjang/tes),
     * sehingga memo di properti akan membuat pengaturan basi selamanya.
     */
    public function all(): array
    {
        $request = request();
        if (!$request->attributes->has('ai_settings')) {
            $request->attributes->set('ai_settings', AiSetting::current());
        }

        return $request->attributes->get('ai_settings');
    }

    public function csPhone(): string
    {
        return (string) $this->all()['cs_phone'];
    }

    public function csHours(): string
    {
        return (string) $this->all()['cs_hours'];
    }

    public function csWaUrl(): string
    {
        $digits = preg_replace('/\D+/', '', $this->csPhone());
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1); // 0898... -> 62898...
        }

        return 'https://wa.me/' . $digits . '?text=Halo%20Admin%20Customer%20Service%20Amania,%20saya%20membutuhkan%20bantuan%20terkait%20platform%20Amania.';
    }
}
