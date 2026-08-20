<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QualificationResult extends Model
{
    use HasFactory;

    protected $fillable = [
        'domain_check_id', 'ruleset_version', 'automated_status',
        'reason', 'exception_triggered', 'thresholds_used',
    ];

    protected $casts = [
        'exception_triggered' => 'boolean',
        'thresholds_used' => 'array',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
