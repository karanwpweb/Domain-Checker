<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiLog extends Model
{
    use HasFactory;

    protected $fillable = ['provider', 'domain_check_id', 'request', 'response', 'status', 'cost', 'at'];

    protected $casts = [
        'request' => 'array',
        'response' => 'array',
        'cost' => 'float',
        'at' => 'datetime',
    ];

    public function domainCheck(): BelongsTo
    {
        return $this->belongsTo(DomainCheck::class);
    }
}
