<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiChatLog extends Model
{
    protected $fillable = [
        'uuid', 'feedback', 'feedback_comment',
        'user_id', 'session_id', 'message', 'response',
        'engine', 'model', 'http_code', 'finish_reason', 'fallback_reason',
        'latency_ms', 'first_token_ms', 'rag_docs', 'has_transaction', 'ip_address',
        'route', 'intent', 'confidence', 'tokens_in', 'tokens_out',
    ];

    protected $casts = [
        'has_transaction' => 'boolean',
        'confidence'      => 'float',
    ];
}
