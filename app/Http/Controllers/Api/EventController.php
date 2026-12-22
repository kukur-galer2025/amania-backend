<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EventController extends Controller
{
    /** Kolom yang hanya boleh dilihat peserta terdaftar (lewat /my-events), bukan katalog publik. */
    private const PRIVATE_EVENT_FIELDS = ['join_link', 'join_instructions', 'certificate_link', 'recording_link'];

    /**
     * Menampilkan daftar semua event (Katalog)
     */
    public function index(Request $request)
    {
        try {
            $search = $request->query('search');

            $query = Event::with('organizer:id,name,avatar,role,bio')->latest();

            // Pencarian tahan salah ketik (judul, penyelenggara, isi); hasil diurutkan menurut relevansi.
            $matchedIds = null;
            if ($search) {
                $matchedIds = app(\App\Services\Search\FuzzySearch::class)->ids((string) $search, 'event', 200);
                $query->whereIn('id', $matchedIds ?: [0]);
            }

            // 🔥 LOGIKA FILTER EVENT SEDANG BERJALAN / AKAN DATANG 🔥
            if ($request->query('running') == '1') {
                $query->where('end_time', '>=', now());
            }

            // Katalog publik: jangan kirim link akses yang hanya untuk peserta terdaftar.
            $events = $query->get()->makeHidden(self::PRIVATE_EVENT_FIELDS);
            if ($matchedIds) {
                $rank = array_flip($matchedIds);
                $events = $events->sortBy(fn ($e) => $rank[$e->id] ?? PHP_INT_MAX)->values();
            }
            \App\Services\Recommend\Popularity::attach($events, 'event');

            return response()->json([
                'success' => true,
                'message' => 'Daftar event berhasil diambil',
                'data'    => $events
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data event',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Menampilkan detail event khusus HALAMAN KATALOG (Bukan Ruang Kelas)
     */
    public function show(Request $request, $slug)
    {
        try {
            $event = Event::with(['materials', 'speakers', 'bankAccounts', 'organizer:id,name,avatar,role,bio'])
                ->where(function ($q) use ($slug) {
                    $q->where('slug', $slug)->orWhere('id', $slug);
                })
                ->first();

            if (!$event) {
                return response()->json([
                    'success' => false, 
                    'message' => 'Maaf, event tidak ditemukan'
                ], 404);
            }

            // Inisialisasi default pendaftaran user (Hanya untuk keperluan visualisasi tombol UI)
            $event->user_registration = null; 

            // Cek jika user sedang login
            $user = auth('sanctum')->user();
            if ($user) {
                $event->user_registration = Registration::where('user_id', $user->id)
                    ->where('event_id', $event->id)
                    ->whereIn('status', ['pending', 'verified'])
                    ->first();
            }

            // 🔥 LOGIKA KEAMANAN KATALOG PUBLIK 🔥
            $event->makeHidden(self::PRIVATE_EVENT_FIELDS);

            // Kunci paksa semua materi (Hanya terlihat judul materi saja)
            $event->materials->transform(function ($material) {
                $material->link = null;
                $material->file_path = null;
                $material->video_path = null;
                $material->is_locked = true; 
                return $material;
            });

            \App\Services\Recommend\Popularity::recordView('event', $event->id, $request);

            return response()->json([
                'success' => true,
                'message' => 'Detail katalog event berhasil ditemukan',
                'data'    => $event
            ], 200);

        } catch (\Exception $e) {
            Log::error("Error Detail Event Katalog: " . $e->getMessage()); 
            
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}