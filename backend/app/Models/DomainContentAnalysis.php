<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainContentAnalysis extends Model
{
    use HasFactory;

    protected $table = 'domain_content_analysis';

    protected $fillable = ['domain_check_id', 'category', 'status', 'confidence', 'reason', 'evidence_refs'];

    protected $casts = [
        'confidence' => 'float',
        'evidence_refs' => 'array',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
