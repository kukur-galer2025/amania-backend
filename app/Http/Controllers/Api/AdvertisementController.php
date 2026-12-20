<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use Illuminate\Http\Request;

class AdvertisementController extends Controller
{
    public function index(Request $request)
    {
        $query = Advertisement::where('is_active', true);

        if ($request->filled('placement')) {
            $slot = (string) $request->placement;
            $slot = Advertisement::LEGACY[$slot] ?? $slot;
            $query->whereJsonContains('placement', $slot);
        }

        $ads = $query->orderBy('order', 'asc')
            ->orderBy('created_at', 'desc')
            ->get(['id', 'placement', 'title', 'image_path', 'image_mobile_path', 'url', 'order']);

        return response()->json([
            'success' => true,
            'data' => $ads,
        ]);
    }
}
