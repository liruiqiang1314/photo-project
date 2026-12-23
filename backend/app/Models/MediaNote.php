<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaNote extends Model
{
    protected $fillable = ['media_id', 'title', 'body', 'location', 'people_note', 'edit_state'];
    public function media() { return $this->belongsTo(Media::class); }
}
