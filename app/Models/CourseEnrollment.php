<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseEnrollment extends Model
{
    protected $fillable = [
        'reference',
        'tripay_reference',
        'user_id',
        'course_id',
        'amount',
        'voucher_code',
        'discount_amount',
        'checkout_url',
        'payment_method',
        'payment_proof',
        'expired_time',
        'status',
        'rejection_reason',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
