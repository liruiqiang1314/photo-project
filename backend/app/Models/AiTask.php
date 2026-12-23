<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiTask extends Model
{
    protected $fillable = ['media_id', 'kind', 'status', 'attempts', 'claimed_at', 'last_error'];
    protected $casts = ['claimed_at' => 'datetime'];
}
