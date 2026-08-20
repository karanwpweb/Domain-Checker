<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrawlRun extends Model
{
    use HasFactory;

    protected $fillable = ['domain_check_id', 'status', 'pages_crawled', 'started_at', 'finished_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(CrawlEvidence::class);
    }
}
