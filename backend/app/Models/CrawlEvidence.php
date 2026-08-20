<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrawlEvidence extends Model
{
    use HasFactory;

    protected $table = 'crawl_evidence';

    protected $fillable = ['crawl_run_id', 'url', 'page_type', 'excerpt', 'fetched_at'];

    protected $casts = [
        'fetched_at' => 'datetime',
    ];

    public function crawlRun(): BelongsTo
    {
        return $this->belongsTo(CrawlRun::class);
    }
}
