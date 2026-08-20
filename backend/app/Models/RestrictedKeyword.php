<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestrictedKeyword extends Model
{
    use HasFactory;

    protected $fillable = ['category_id', 'term', 'type'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(RestrictedCategory::class, 'category_id');
    }
}
