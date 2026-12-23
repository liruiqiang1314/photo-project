<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\MediaNote;
use Illuminate\Http\Request;

class TimelineController extends Controller
{
    public function index(Request $request)
    {
        $q = Media::query()->where('status', 'done')->orderByDesc('taken_at')->orderByDesc('id');
        if ($filter = $request->query('type')) {
            $q->where('type', $filter);
        }
        $media = $q->limit(300)->get();

        $groups = $media->groupBy(fn ($m) => $m->taken_at?->format('Y年m月') ?? '未知时间');
        $counts = [
            'all' => Media::where('status', 'done')->count(),
            'photo' => Media::where('type', 'photo')->where('status', 'done')->count(),
            'video' => Media::where('type', 'video')->where('status', 'done')->count(),
        ];
        return view('timeline', compact('groups', 'counts'));
    }
}
