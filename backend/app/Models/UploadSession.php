<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UploadSession extends Model
{
    protected $fillable = ['user_id', 'name', 'size', 'sha256', 'chunk_size', 'status', 'media_id'];
    public function chunks() { return $this->hasMany(MediaChunk::class, 'upload_session_id'); }
    public function media() { return $this->belongsTo(Media::class); }
}
