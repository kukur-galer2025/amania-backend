<?php

namespace App\Models;

use App\Services\Ai\KnowledgeBase;
use Illuminate\Database\Eloquent\Model;

class AiKnowledgeItem extends Model
{
    protected $fillable = ['title', 'category', 'content', 'keywords', 'is_pinned', 'is_active'];

    protected $casts = [
        'is_pinned' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Setiap perubahan basis pengetahuan langsung membersihkan cache katalog chatbot,
     * sehingga edit admin berlaku seketika tanpa menunggu TTL.
     */
    protected static function booted(): void
    {
        $flush = fn () => KnowledgeBase::flushCatalogCache();
        static::saved($flush);
        static::deleted($flush);
    }
}
