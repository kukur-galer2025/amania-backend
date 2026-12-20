<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\ImageHelper;
use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdvertisementController extends Controller
{
    public function index()
    {
        $ads = Advertisement::orderBy('order', 'asc')->orderBy('created_at', 'desc')->get();
        return response()->json([
            'success' => true,
            'data' => $ads,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate($this->rules(true));
        $placement = $this->parsePlacement($request->placement);

        $ad = Advertisement::create([
            'placement' => $placement,
            'title' => $request->title,
            'image_path' => $this->storeImage($request->file('image')),
            'image_mobile_path' => $this->mobileAllowed($placement) && $request->hasFile('image_mobile')
                ? $this->storeImage($request->file('image_mobile'), true)
                : null,
            'url' => $request->url,
            'is_active' => $request->boolean('is_active', true),
            'order' => (int) ($request->order ?? 0),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Iklan berhasil ditambahkan.',
            'data' => $ad,
        ]);
    }

    public function update(Request $request, $id)
    {
        $ad = Advertisement::findOrFail($id);
        $request->validate($this->rules(false));
        $placement = $this->parsePlacement($request->placement);

        $data = [
            'placement' => $placement,
            'title' => $request->title,
            'url' => $request->url,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $ad->is_active,
            'order' => $request->has('order') ? (int) $request->order : $ad->order,
        ];

        if ($request->hasFile('image')) {
            $this->deleteFile($ad->image_path);
            $data['image_path'] = $this->storeImage($request->file('image'));
        }

        // Gambar ponsel hanya berlaku untuk format banner; hapus bila diminta atau format berubah.
        if (!$this->mobileAllowed($placement) || $request->boolean('remove_image_mobile')) {
            $this->deleteFile($ad->image_mobile_path);
            $data['image_mobile_path'] = null;
        }
        if ($this->mobileAllowed($placement) && $request->hasFile('image_mobile')) {
            $this->deleteFile($ad->image_mobile_path);
            $data['image_mobile_path'] = $this->storeImage($request->file('image_mobile'), true);
        }

        $ad->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Iklan berhasil diperbarui.',
            'data' => $ad,
        ]);
    }

    public function toggleActive($id)
    {
        $ad = Advertisement::findOrFail($id);
        $ad->is_active = !$ad->is_active;
        $ad->save();

        return response()->json([
            'success' => true,
            'message' => 'Status iklan berhasil diubah.',
            'data' => $ad,
        ]);
    }

    public function destroy($id)
    {
        $ad = Advertisement::findOrFail($id);
        $this->deleteFile($ad->image_path);
        $this->deleteFile($ad->image_mobile_path);
        $ad->delete();

        return response()->json([
            'success' => true,
            'message' => 'Iklan berhasil dihapus.',
        ]);
    }

    /* ------------------------------------------------------------------ */

    private function rules(bool $creating): array
    {
        return [
            'placement' => 'required',
            'title' => 'required|string|max:255',
            'image' => ($creating ? 'required' : 'nullable') . '|image|mimes:jpeg,jpg,png,webp,gif|max:10240',
            'image_mobile' => 'nullable|image|mimes:jpeg,jpg,png,webp,gif|max:10240',
            'url' => 'nullable|url|max:255',
            'is_active' => 'nullable|boolean',
            'order' => 'nullable|integer|min:0|max:9999',
        ];
    }

    /**
     * Terima JSON '["beranda_atas"]' atau 'a,b'. Kunci harus slot yang dikenal
     * dan semuanya memakai format ukuran yang sama (satu gambar = satu format).
     */
    private function parsePlacement($input): array
    {
        $list = is_array($input) ? $input : json_decode((string) $input, true);
        if (!is_array($list)) $list = explode(',', (string) $input);

        $slots = [];
        foreach ($list as $p) {
            $p = trim((string) $p);
            $p = Advertisement::LEGACY[$p] ?? $p;
            if ($p !== '' && array_key_exists($p, Advertisement::SLOTS)) $slots[] = $p;
        }
        $slots = array_values(array_unique($slots));

        if (!$slots) {
            throw ValidationException::withMessages(['placement' => 'Pilih minimal satu posisi iklan yang valid.']);
        }
        $formats = array_unique(array_map(fn ($s) => Advertisement::SLOTS[$s], $slots));
        if (count($formats) > 1) {
            throw ValidationException::withMessages(['placement' => 'Posisi yang dipilih harus memakai format ukuran yang sama.']);
        }

        return $slots;
    }

    private function mobileAllowed(array $slots): bool
    {
        return Advertisement::SLOTS[$slots[0]] === 'banner';
    }

    /** Simpan sebagai WebP tanpa memotong; batas dimensi cukup besar agar banner 1600px tetap tajam. */
    private function storeImage($file, bool $mobile = false): ?string
    {
        return $mobile
            ? ImageHelper::compressAndStore($file, 'advertisements', 1200, 1200, 82)
            : ImageHelper::compressAndStore($file, 'advertisements', 2000, 2000, 82);
    }

    private function deleteFile(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
