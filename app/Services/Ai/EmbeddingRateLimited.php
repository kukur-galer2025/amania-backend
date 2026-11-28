<?php

namespace App\Services\Ai;

/**
 * API embedding menolak karena batas laju/kuota (HTTP 429). Dibedakan dari kegagalan lain agar pengindeks
 * berhenti dan menunggu, bukan mencoba ulang dan menghabiskan kuota harian.
 */
class EmbeddingRateLimited extends \RuntimeException
{
}
