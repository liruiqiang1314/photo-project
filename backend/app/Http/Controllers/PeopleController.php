<?php

namespace App\Http\Controllers;

use App\Models\Person;
use App\Models\MediaFace;
use Illuminate\Support\Facades\DB;

class PeopleController extends Controller
{
    public function index()
    {
        // 人物组 + 媒体计数（照片数 / 视频数）
        $people = Person::query()
            ->leftJoin('media_faces', 'media_faces.person_id', '=', 'people.id')
            ->leftJoin('media', 'media.id', '=', 'media_faces.media_id')
            ->groupBy('people.id')
            ->selectRaw("people.id, people.name, people.cover_face_id,
                COUNT(DISTINCT CASE WHEN media.type='photo' THEN media.id END) AS photos,
                COUNT(DISTINCT CASE WHEN media.type='video' THEN media.id END) AS videos")
            ->orderByDesc('photos')
            ->get();
        $covers = Person::whereIn('id', $people->pluck('id'))->with('coverFace')->get()->keyBy('id');
        return view('people', compact('people', 'covers'));
    }
}
