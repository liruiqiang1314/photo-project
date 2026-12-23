<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\MediaNote;
use App\Models\Tag;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaController extends Controller
{
    /** 详情页：视频帧、人物关联、备注 */
    public function show(Media $media)
    {
        $media->load(['note', 'frames', 'people', 'tags']);
        $faces = $media->faces()->with('person')->get();
        return view('media.show', compact('media', 'faces'));
    }

    /** 备注查看（JSON，供阅读器弹层） */
    public function noteJson(Media $media)
    {
        $note = $media->note()->first();
        return response()->json([
            'media_id' => $media->id,
            'title' => $note->title ?? null,
            'body' => $note->body ?? '',
            'location' => $note->location ?? '',
            'people_note' => $note->people_note ?? '',
            'tags' => $media->tags()->pluck('name'),
            'edit_state' => $note->edit_state ?? 'ai_draft',
            'thumb' => $media->thumb_path ? route('media.thumb', $media) : null,
            'people' => $media->people()->get(['people.id', 'people.name'])->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name ?? '未命名',
            ]),
        ]);
    }

    /** 备注保存：标题、正文、标签、地点、人物说明（人工编辑流程） */
    public function noteStore(Request $request, Media $media)
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:200',
            'body' => 'nullable|string|max:5000',
            'location' => 'nullable|string|max:200',
            'people_note' => 'nullable|string|max:2000',
            'tags' => 'nullable|string|max:500',
            'edit_state' => 'nullable|in:ai_draft,editing,confirmed',
        ]);
        $note = $media->note()->firstOrCreate(
            ['media_id' => $media->id],
            ['title' => null, 'body' => '', 'edit_state' => 'ai_draft']
        );
        $upd = [];
        foreach (['title', 'body', 'location', 'people_note'] as $f) {
            if ($request->has($f)) {
                $upd[$f] = $data[$f];
            }
        }
        if ($request->has('edit_state')) {
            $upd['edit_state'] = $data['edit_state'];
        } elseif (empty($upd)) {
            $upd['edit_state'] = $note->edit_state ?: 'ai_draft'; // 无实质修改不降级
        } elseif ($note->edit_state === 'ai_draft') {
            $upd['edit_state'] = 'editing';                       // 有人工编辑 → 编辑中
        }
        $note->update($upd);
        if (array_key_exists('tags', $data)) {
            $ids = [];
            foreach (preg_split('/[,，\s]+/u', trim($data['tags'])) as $name) {
                if ($name !== '') {
                    $ids[] = Tag::firstOrCreate(['name' => $name])->id;
                }
            }
            $media->tags()->sync($ids);
        }
        if ($request->wantsJson()) {
            return response()->json(['ok' => true]);
        }
        return back()->with('ok', '备注已保存');
    }

    /** 原文件流（Range 支持，视频可拖动播放）。私有：认证后经控制器流出，不在公开目录 */
    public function file(Media $media, Request $request): StreamedResponse
    {
        $path = rtrim(env('MEDIA_ROOT'), '/') . '/' . $media->original_path;
        abort_unless(is_file($path), 404);
        return $this->streamFile($path, $media->mime ?: 'application/octet-stream', $media->name, $request);
    }

    public function thumb(Media $media)
    {
        $rel = $media->thumb_path ?: $media->cover_path;
        abort_unless($rel, 404);
        $path = rtrim(env('MEDIA_ROOT'), '/') . '/' . $rel;
        abort_unless(is_file($path), 404);
        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function frameThumb(\App\Models\VideoFrame $frame)
    {
        $path = rtrim(env('MEDIA_ROOT'), '/') . '/' . $frame->path;
        abort_unless(is_file($path), 404);
        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function faceThumb(\App\Models\Face $face)
    {
        abort_unless($face->thumb_path, 404);
        $path = rtrim(env('MEDIA_ROOT'), '/') . '/' . $face->thumb_path;
        abort_unless(is_file($path), 404);
        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** 支持 HTTP Range 的流式输出（视频拖动播放） */
    private function streamFile(string $path, string $mime, string $name, Request $request): StreamedResponse
    {
        $size = filesize($path);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        if ($request->header('Range')) {
            if (preg_match('/bytes=(\d*)-(\d*)/', $request->header('Range'), $m)) {
                $start = $m[1] !== '' ? (int) $m[1] : $start;
                $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $end;
                $status = 206;
            }
        }
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => $end - $start + 1,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="' . rawurlencode($name) . '"',
            'Cache-Control' => 'private, max-age=3600',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }
        return response()->stream(function () use ($path, $start, $end) {
            $fh = fopen($path, 'rb');
            fseek($fh, $start);
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($fh)) {
                $chunk = fread($fh, min(1024 * 512, $remaining));
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            fclose($fh);
        }, $status, $headers);
    }
}
