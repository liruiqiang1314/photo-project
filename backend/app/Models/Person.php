<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Person extends Model
{
    protected $fillable = ['name', 'cover_face_id'];
    public function coverFace() { return $this->belongsTo(Face::class, 'cover_face_id'); }
}
