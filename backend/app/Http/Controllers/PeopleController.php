<?php

namespace App\Http\Controllers;

use App\Models\Person;
use App\Models\MediaFace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PeopleController extends Controller
{
    /** 人物详情（含关联媒体，编辑入口） */
    public function show(Person $person)
    {
        $media = \App\Models\Media::whereIn('id', MediaFace::where('person_id', $person->id)->pluck('media_id'))
            ->orderByDesc('taken_at')->limit(60)->get();
        $faceThumb = \App\Models\Face::find($person->cover_face_id);
        return view('people.show', compact('person', 'media', 'faceThumb'));
    }

    /** 重命名：保存后 person_id 与 media/faces 关联不变（只改 people.name） */
    public function rename(Request $request, Person $person)
    {
        $data = $request->validate([
            'name' => 'required|string|max:50',   // 空名称/超长名称在此校验失败
        ]);
        $person->update(['name' => trim($data['name'])]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'id' => $person->id, 'name' => $person->name]);
        }
        return redirect()->route('people')->with('ok', '人物已重命名为「' . $person->name . '」');
    }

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
