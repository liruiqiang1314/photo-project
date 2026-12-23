<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaFace extends Model
{
    protected $fillable = ['media_id', 'person_id', 'face_id', 'frame_id'];
}
