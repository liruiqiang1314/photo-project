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
    public function file(Media $media, Request $request): \Symfony\Component\HttpFoundation\Response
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
    private function streamFile(string $path, string $mime, string $name, Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $size = filesize($path);

        // ---- Range 解析与合法范围校验（RFC 7233）----
        // 异常 Range：起点越界 / 反向区间(start>end) → 416 + Content-Range: bytes *\/size
        // 空文件任何 Range 均不可满足
        if ($request->header('Range') !== null) {
            $rangeHeader = trim($request->header('Range'));
            if (!preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m)) {
                // 格式非法（多区间/单位错误等）：忽略 Range，按 200 全量返回
                return $this->fullFileResponse($path, $mime, $name, $size);
            }
            $start = $m[1] !== '' ? (int) $m[1] : null;
            $end = $m[2] !== '' ? (int) $m[2] : null;

            if ($start === null && $end === null) {
                // bytes=- 形式无意义：按全量处理
                return $this->fullFileResponse($path, $mime, $name, $size);
            }
            if ($start === null) {
                // 后缀区间 bytes=-N：取文件最后 N 字节；N=0 不可满足
                $length = $end;
                if ($length === 0 || $size === 0) {
                    return $this->rangeNotSatisfiable($size);
                }
                $start = max(0, $size - $length);
                $end = $size - 1;
            } else {
                // 前缀/闭区间：start 越界或 start > end 均为不可满足
                if ($start >= $size || ($end !== null && $end < $start)) {
                    return $this->rangeNotSatisfiable($size);
                }
                $end = $end !== null ? min($end, $size - 1) : $size - 1;
            }

            $headers = [
                'Content-Type' => $mime,
                'Content-Length' => $end - $start + 1,
                'Accept-Ranges' => 'bytes',
                'Content-Disposition' => 'inline; filename="' . rawurlencode($name) . '"',
                'Cache-Control' => 'private, max-age=3600',
                'Content-Range' => "bytes $start-$end/$size",
            ];
            return $this->streamRange($path, $start, $end, 206, $headers);
        }

        return $this->fullFileResponse($path, $mime, $name, $size);
    }

    /** 200 全量响应 */
    private function fullFileResponse(string $path, string $mime, string $name, int $size): StreamedResponse
    {
        return $this->streamRange($path, 0, $size - 1, 200, [
            'Content-Type' => $mime,
            'Content-Length' => $size,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="' . rawurlencode($name) . '"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** 416 Range Not Satisfiable */
    private function rangeNotSatisfiable(int $size): \Symfony\Component\HttpFoundation\Response
    {
        return response('', 416, [
            'Content-Range' => "bytes */{$size}",
            'Accept-Ranges' => 'bytes',
        ]);
    }

    /** 按区间流式输出 */
    private function streamRange(string $path, int $start, int $end, int $status, array $headers): StreamedResponse
    {
        return response()->stream(function () use ($path, $start, $end) {
            if ($end < $start) {
                return; // 空区间（空文件 200 全量）安全返回
            }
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
