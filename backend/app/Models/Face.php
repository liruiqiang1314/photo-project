<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Face extends Model
{
    protected $fillable = ['media_id', 'frame_id', 'person_id', 'vec', 'box', 'thumb_path'];
}
