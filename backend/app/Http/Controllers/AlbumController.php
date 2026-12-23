<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Person;
use App\Models\MediaFace;
use App\Models\MediaNote;
use Illuminate\Http\Request;

class AlbumController extends Controller
{
    /** 全景漫游页（真实热点数据嵌入） */
    public function vr(Request $request)
    {
        $years = Media::where('type', 'photo')->where('status', 'done')
            ->whereNotNull('taken_at')
            ->selectRaw("substr(taken_at,1,4) y, COUNT(*) c")->groupBy('y')->orderByDesc('y')->get();
        $people = Person::query()
            ->leftJoin('media_faces', 'media_faces.person_id', '=', 'people.id')
            ->groupBy('people.id')
            ->selectRaw('people.id, people.name, COUNT(DISTINCT media_faces.media_id) c')
            ->orderByDesc('c')->limit(12)->get();
        $locations = MediaNote::whereNotNull('location')->where('location', '!=', '')
            ->join('media', 'media.id', '=', 'media_notes.media_id')
            ->selectRaw('media_notes.location, COUNT(DISTINCT media.id) c')
            ->groupBy('location')->orderByDesc('c')->limit(8)->get();
        $yearsJson = $years->map(fn ($y) => ['key' => (string) $y->y, 'label' => $y->y . ' 年册', 'count' => (int) $y->c]);
        $peopleJson = $people->map(fn ($p) => ['key' => (string) $p->id, 'label' => ($p->name ?? '未命名人物') . ' 的相册', 'count' => (int) $p->c]);
        $locJson = $locations->map(fn ($l) => ['key' => $l->location, 'label' => '📍 ' . $l->location, 'count' => (int) $l->c]);
        return view('vr', [
            'yearAlbums' => $yearsJson,
            'peopleAlbums' => $peopleJson,
            'locationAlbums' => $locJson,
        ]);
    }

    /** 相册阅读器（真实照片翻页） */
    public function show(Request $request, string $type, string $key)
    {
        $q = Media::where('status', 'done');
        $title = '';
        if ($type === 'year') {
            abort_unless(preg_match('/^\d{4}$/', $key), 404);
            $q->whereYear('taken_at', $key)->orderBy('taken_at')->orderBy('id');
            $title = $key . ' 年册';
        } elseif ($type === 'person') {
            $person = Person::findOrFail((int) $key);
            $q->whereIn('id', MediaFace::where('person_id', $person->id)->pluck('media_id'))
                ->orderBy('taken_at')->orderBy('id');
            $title = ($person->name ?? '未命名人物') . ' 的相册';
        } elseif ($type === 'location') {
            $q->whereIn('id', MediaNote::where('location', $key)->pluck('media_id'))
                ->orderBy('taken_at')->orderBy('id');
            $title = '📍 ' . $key;
        } else {
            abort(404);
        }
        $items = $q->get(['id', 'type', 'name', 'thumb_path', 'cover_path', 'taken_at', 'duration_sec'])
            ->map(fn ($m) => [
                'id' => $m->id,
                'type' => $m->type,
                'video' => $m->type === 'video' && $m->duration_sec ? gmdate('i:s', $m->duration_sec) : null,
                'cap' => ($m->taken_at?->format('Y-m-d') ?? '') . ' · ' . $m->name,
                'thumb' => $m->thumb_path || $m->cover_path ? route('media.thumb', $m) : null,
            ]);
        return view('albums.show', ['title' => $title, 'items' => $items, 'type' => $type, 'key' => $key]);
    }
}
