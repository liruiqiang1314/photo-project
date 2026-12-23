<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Face extends Model
{
    protected $fillable = ['media_id', 'frame_id', 'person_id', 'vec', 'box', 'thumb_path'];

    public function person() { return $this->belongsTo(Person::class); }
    public function media() { return $this->belongsTo(Media::class); }
    public function frame() { return $this->belongsTo(VideoFrame::class, 'frame_id'); }
}
