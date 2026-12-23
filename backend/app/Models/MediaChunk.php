<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaChunk extends Model
{
    protected $fillable = ['upload_session_id', 'chunk_index', 'size'];
    public $timestamps = true;
}
