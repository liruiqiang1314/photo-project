<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Media extends Model
{
    protected $fillable = [
        'user_id', 'type', 'name', 'mime', 'size', 'sha256', 'original_path',
        'thumb_path', 'cover_path', 'width', 'height', 'duration_sec', 'playable',
        'gps_lat', 'gps_lng', 'taken_at', 'status', 'processed_at',
    ];
    protected $casts = ['taken_at' => 'datetime', 'processed_at' => 'datetime', 'playable' => 'boolean', 'size' => 'integer'];

    public function note() { return $this->hasOne(MediaNote::class); }
    public function faces() { return $this->hasMany(Face::class); }
    public function frames() { return $this->hasMany(VideoFrame::class)->orderBy('seconds'); }
    public function people()
    {
        return $this->belongsToMany(Person::class, 'media_faces', 'media_id', 'person_id')->distinct();
    }
    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'media_tags');
    }
}
