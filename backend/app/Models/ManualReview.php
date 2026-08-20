<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManualReview extends Model
{
    use HasFactory;

    protected $fillable = ['domain_check_id', 'reviewer_id', 'decision', 'notes', 'reviewed_at'];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
