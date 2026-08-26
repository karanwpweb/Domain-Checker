<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainContentAnalysis extends Model
{
    use HasFactory;

    protected $table = 'domain_content_analysis';

    protected $fillable = [
        'domain_check_id',
        'category',
        'status',
        'confidence',
        'reason',
        'evidence_refs',
        'sitemap_urls_seen',
        'article_pages_read',
        'niche',
        'niche_confidence',
        'niche_reason',
        'analysis_source',
        'classifier_error',
        'niche_category',
        'is_multi_topic',
        'multi_topic_reason',
    ];

    protected $casts = [
        'confidence' => 'float',
        'niche_confidence' => 'float',
        'evidence_refs' => 'array',
        'is_multi_topic' => 'boolean',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
