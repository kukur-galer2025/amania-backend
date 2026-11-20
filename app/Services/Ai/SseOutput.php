<?php

namespace App\Services\Ai;

/**
 * Pembantu keluaran SSE: mendorong buffer ke klien segera (dipakai controller & GeminiClient).
 */
class SseOutput
{
    public static function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
