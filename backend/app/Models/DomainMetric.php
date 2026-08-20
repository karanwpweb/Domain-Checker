<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainMetric extends Model
{
    use HasFactory;

    protected $fillable = [
        'domain_check_id', 'dr', 'dr_source', 'dr_fetched_at',
        'worldwide_traffic', 'us_traffic', 'us_share', 'provider_status', 'errors',
    ];

    protected $casts = [
        'dr_fetched_at' => 'datetime',
        'us_share' => 'float',
        'provider_status' => 'array',
        'errors' => 'array',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
