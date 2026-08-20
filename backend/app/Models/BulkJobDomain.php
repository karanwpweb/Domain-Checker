<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkJobDomain extends Model
{
    use HasFactory;

    protected $fillable = ['bulk_job_id', 'domain_check_id'];

    public function bulkJob(): BelongsTo
    {
        return $this->belongsTo(BulkJob::class);
    }

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
