<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestrictedCategory extends Model
{
    use HasFactory;

    protected $fillable = ['slug', 'label', 'enabled'];

    protected $casts = [
        'enabled' => 'boolean',
    ];

    public function keywords(): HasMany
    {
        return $this->hasMany(RestrictedKeyword::class, 'category_id');
    }
}
