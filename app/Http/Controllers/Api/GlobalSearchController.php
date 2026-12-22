<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Search\FuzzySearch;
use Illuminate\Http\Request;

class GlobalSearchController extends Controller
{
    /**
     * Pencarian global tahan salah ketik: event, kursus, e-produk, dan artikel.
     * Bila ada kata yang dikoreksi, `suggestion` berisi saran ejaan ("Mungkin maksud Anda …").
     */
    public function search(Request $request, FuzzySearch $search)
    {
        $query = trim(mb_substr((string) $request->get('q', ''), 0, 100));

        if ($query === '') {
            return response()->json([
                'success' => true, 'events' => [], 'courses' => [], 'articles' => [], 'eproducts' => [],
                'suggestion' => null, 'total' => 0,
            ]);
        }

        $result = $search->search($query, null, 5);
        $shape = fn (array $c) => [
            'id' => $c['id'],
            'type' => $c['type'],
            'title' => $c['title'],
            'slug' => $c['slug'],
            'link' => $c['link'],
            'image' => $c['image'] ?? null,
            'start_time' => $c['start_time'] ?? null,
            'available' => $c['available'] ?? true,
            'author_name' => $c['author'] ?? 'Amania',
            'category' => $c['category'] ?? null,
            'price' => $c['price'] ?? 0,
            'formatted_price' => ($c['price'] ?? 0) > 0 ? 'Rp ' . number_format($c['price'], 0, ',', '.') : 'Gratis',
        ];

        return response()->json([
            'success' => true,
            'message' => 'Pencarian global berhasil',
            'events' => array_map($shape, $result['results']['event']),
            'courses' => array_map($shape, $result['results']['course']),
            'articles' => array_map($shape, $result['results']['article']),
            'eproducts' => array_map($shape, $result['results']['eproduct']),
            'suggestion' => $result['suggestion'],
            'total' => $result['total'],
        ]);
    }
}
