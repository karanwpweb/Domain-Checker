<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DomainCheck extends Model
{
    use HasFactory;

    protected $fillable = ['domain_id', 'raw_input', 'user_id', 'bulk_job_id', 'status', 'submitted_at'];

    protected $casts = [
        'submitted_at' => 'datetime',
    ];

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bulkJob(): BelongsTo
    {
        return $this->belongsTo(BulkJob::class);
    }

    public function crawlRuns(): HasMany
    {
        return $this->hasMany(CrawlRun::class);
    }

    public function contentAnalysis(): HasOne
    {
        return $this->hasOne(DomainContentAnalysis::class);
    }

    public function metrics(): HasOne
    {
        return $this->hasOne(DomainMetric::class);
    }

    public function qualificationResult(): HasOne
    {
        return $this->hasOne(QualificationResult::class);
    }

    public function manualReview(): HasOne
    {
        return $this->hasOne(ManualReview::class);
    }
}
