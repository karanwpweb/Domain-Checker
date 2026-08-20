<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BulkJob extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'filename', 'status', 'counts', 'summary', 'cancelled_at'];

    protected $casts = [
        'counts' => 'array',
        'summary' => 'array',
        'cancelled_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function domainChecks(): HasMany
    {
        return $this->hasMany(DomainCheck::class);
    }

    public function bulkJobDomains(): HasMany
    {
        return $this->hasMany(BulkJobDomain::class);
    }
}
