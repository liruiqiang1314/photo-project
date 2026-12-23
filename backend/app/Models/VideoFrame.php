<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VideoFrame extends Model
{
    protected $fillable = ['media_id', 'frame_index', 'seconds', 'path', 'source'];
    public function media() { return $this->belongsTo(Media::class); }
}
