<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\UploadSession;
use App\Models\MediaChunk;
use App\Models\AiTask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UploadController extends Controller
{
    public function page()
    {
        return view('upload');
    }

    /** 创建上传会话 / 重复检测 */
    public function init(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'size' => 'required|integer|min:1|max:' . (env('MAX_UPLOAD_GB', 20) * 1024 * 1024 * 1024),
            'sha256' => 'required|string|size:64|regex:/^[a-f0-9]{64}$/',
        ]);
        $maxSize = (int) config('photo.chunk_size_mb', env('CHUNK_SIZE_MB', 5)) * 1024 * 1024;

        // sha256 重复检测：已有同名内容直接返回已入库
        $existing = Media::where('sha256', $data['sha256'])->first();
        if ($existing) {
            return response()->json(['duplicate' => true, 'media_id' => $existing->id, 'name' => $existing->name]);
        }

        $session = UploadSession::create([
            'user_id' => $request->user()->id,
            'name' => $data['name'],
            'size' => $data['size'],
            'sha256' => $data['sha256'],
            'chunk_size' => $maxSize,
            'status' => 'pending',
        ]);
        $total = (int) ceil($data['size'] / $maxSize);
        return response()->json([
            'duplicate' => false,
            'session_id' => $session->id,
            'chunk_size' => $maxSize,
            'total_chunks' => $total,
            'received' => [],     // 断点续传：已收分片索引
        ]);
    }

    /** 断点续传：查询已收分片 */
    public function status(Request $request, UploadSession $session)
    {
        abort_unless($session->user_id === $request->user()->id, 403);
        return response()->json([
            'status' => $session->status,
            'chunk_size' => $session->chunk_size,
            'total_chunks' => (int) ceil($session->size / $session->chunk_size),
            'received' => $session->chunks()->pluck('chunk_index'),
            'media_id' => $session->media_id,
        ]);
    }

    /** 单分片上传：流式写入，分片大小严格按会话 chunk_size 校验（最后一片允许剩余量） */
    public function chunk(Request $request, UploadSession $session, int $index)
    {
        abort_unless($session->user_id === $request->user()->id, 403);
        abort_unless($session->status === 'pending', 409, '会话已完成');
        $total = (int) ceil($session->size / $session->chunk_size);
        abort_if($index < 0 || $index >= $total, 400, '分片越界');

        // 分片上限：普通片 = chunk_size；最后一片 = 文件剩余字节数（允许更小，不允许超额）
        $expected = $index === $total - 1
            ? $session->size - ($total - 1) * $session->chunk_size
            : $session->chunk_size;

        // ---- 前置限流（在读任何 body 之前）----
        // 必须携带合法 Content-Length：缺失（含 chunked transfer）→ 411 Length Required；
        // 超额 → 413。缺失时长度的请求体绝不读入内存，保住"内存有界"保证。
        $cl = $request->header('Content-Length');
        if ($cl === null || $cl === '' || !ctype_digit(trim($cl))) {
            abort(411, 'Content-Length required');
        }
        $contentLength = (int) $cl;
        abort_if($contentLength > $expected, 413, "分片超额：本片最大 {$expected} 字节");

        $dir = config('photo.upload_tmp') . '/' . $session->id;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/' . $index . '.part';

        // 前置校验已保证 Content-Length 合法且 <= chunk_size，此处内存占用有界
        $content = $request->getContent();
        if (strlen($content) > $expected) {
            abort(413, "分片超额：本片最大 {$expected} 字节");
        }

        // 覆盖写入（wb）：同一分片重试时重写而非追加，避免重试后内容翻倍导致最终 sha256 校验失败
        $out = fopen($path, 'wb');
        $bytes = strlen($content);
        $offset = 0; // 短写处理：循环写满，失败则中止
        while ($offset < $bytes) {
            $w = fwrite($out, substr($content, $offset));
            if ($w === false || $w === 0) {
                fclose($out);
                abort(500, '磁盘写入失败');
            }
            $offset += $w;
        }
        fclose($out);

        MediaChunk::updateOrCreate(
            ['upload_session_id' => $session->id, 'chunk_index' => $index],
            ['size' => $bytes]
        );
        $received = $session->chunks()->count();
        return response()->json(['ok' => true, 'index' => $index, 'received' => $received, 'total' => $total]);
    }

    /** 完成上传：拼装 → 原文件落盘 → 入库 → 任务入队 */
    public function complete(Request $request, UploadSession $session)
    {
        abort_unless($session->user_id === $request->user()->id, 403);
        abort_unless($session->status === 'pending', 409, '会话已完成');

        $total = (int) ceil($session->size / $session->chunk_size);
        $received = $session->chunks()->pluck('chunk_index')->all();
        sort($received);
        if (count($received) !== $total || $received !== range(0, $total - 1)) {
            return response()->json(['ok' => false, 'error' => 'missing_chunks', 'received' => $received], 409);
        }

        $mediaRoot = rtrim(config('photo.media_root'), '/');
        $ext = strtolower(pathinfo($session->name, PATHINFO_EXTENSION)) ?: 'bin';
        $rel = 'originals/' . date('Y') . '/' . date('m') . '/' . $session->sha256 . '.' . $ext; // 原文件：日期+sha256
        $abs = $mediaRoot . '/' . $rel;
        // 递归创建目录（mkdir recursive 对已存在目录静默返回 false，无 TOCTOU 竞态）
        @mkdir(dirname($abs), 0755, true);

        // 流式拼装（1MB 缓冲）
        if (!file_exists($abs)) {
            $out = fopen($abs, 'wb');
            $dir = config('photo.upload_tmp') . '/' . $session->id;
            for ($i = 0; $i < $total; $i++) {
                $in = fopen($dir . '/' . $i . '.part', 'rb');
                while (!feof($in)) {
                    fwrite($out, fread($in, 1024 * 1024));
                }
                fclose($in);
            }
            fclose($out);
        }

        // 服务端校验 sha256（可选但强烈建议）
        $actual = hash_file('sha256', $abs);
        if ($actual !== $session->sha256) {
            @unlink($abs);
            return response()->json(['ok' => false, 'error' => 'sha_mismatch'], 422);
        }

        $type = in_array(strtolower($ext), ['mp4', 'mov', 'm4v', 'avi', 'mkv', 'webm', '3gp']) ? 'video' : 'photo';
        $media = DB::transaction(function () use ($session, $rel, $type, $ext) {
            $media = Media::create([
                'user_id' => $session->user_id,
                'type' => $type,
                'name' => $session->name,
                'mime' => $type === 'video' ? 'video/' . ($ext === 'mov' ? 'quicktime' : $ext) : 'image/' . ($ext === 'jpg' ? 'jpeg' : $ext),
                'size' => $session->size,
                'sha256' => $session->sha256,
                'original_path' => $rel,
                'status' => 'pending',
            ]);
            $session->update(['status' => 'completed', 'media_id' => $media->id]);
            AiTask::create(['media_id' => $media->id, 'kind' => 'analyze', 'status' => 'pending']);
            return $media;
        });

        // 清理分片
        foreach ($received as $i) {
            @unlink(config('photo.upload_tmp') . '/' . $session->id . '/' . $i . '.part');
        }
        @rmdir(config('photo.upload_tmp') . '/' . $session->id);

        return response()->json(['ok' => true, 'media_id' => $media->id, 'type' => $type]);
    }
}
