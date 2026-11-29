<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ad extends Model
{
    protected $fillable = [
        'title',
        'image',
        'description',
        'active',
        'sort_order',
        'settings',
    ];

    protected $casts = [
        'settings' => 'array',
    ];
}
