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
        $contentLength = (int) $request->header('Content-Length', 0);
        abort_if($contentLength > $expected, 413, "分片超额：本片最大 {$expected} 字节");

        $dir = env('UPLOAD_TMP', storage_path('app/upload-tmp')) . '/' . $session->id;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/' . $index . '.part';

        // 流式写入：每片最多 chunk_size + 4KB 容差后仍超额则中止，防超大请求耗尽内存/磁盘
        $out = fopen($path, $index > 0 && file_exists($path) ? 'ab' : 'wb');
        $limit = $expected + 4096; // 容差 4KB 用于检测超额
        $bytes = 0;
        $overflow = false;
        $fh = fopen('php://input', 'rb');
        while (!feof($fh)) {
            $data = fread($fh, 1024 * 1024);
            if ($data === '' || $data === false) {
                break;
            }
            if ($bytes + strlen($data) > $limit) {
                $overflow = true;
                break;
            }
            // 短写处理：循环写满本次读入的数据，失败则中止
            $remaining = strlen($data);
            $offset = 0;
            while ($remaining > 0) {
                $w = fwrite($out, substr($data, $offset, $remaining));
                if ($w === false) {
                    fclose($out);
                    fclose($fh);
                    abort(500, '磁盘写入失败');
                }
                $offset += $w;
                $remaining -= $w;
            }
            $bytes += strlen($data);
        }
        fclose($fh);
        fclose($out);

        if ($overflow || $bytes > $expected) {
            @unlink($path);
            abort(413, "分片超额：本片最大 {$expected} 字节");
        }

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

        $mediaRoot = rtrim(env('MEDIA_ROOT', '/data/media'), '/');
        $ext = strtolower(pathinfo($session->name, PATHINFO_EXTENSION)) ?: 'bin';
        $rel = 'originals/' . date('Y') . '/' . date('m') . '/' . $session->sha256 . '.' . $ext; // 原文件：日期+sha256
        $abs = $mediaRoot . '/' . $rel;
        // 递归创建目录（mkdir recursive 对已存在目录静默返回 false，无 TOCTOU 竞态）
        @mkdir(dirname($abs), 0755, true);

        // 流式拼装（1MB 缓冲）
        if (!file_exists($abs)) {
            $out = fopen($abs, 'wb');
            $dir = env('UPLOAD_TMP', storage_path('app/upload-tmp')) . '/' . $session->id;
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
            @unlink(env('UPLOAD_TMP', storage_path('app/upload-tmp')) . '/' . $session->id . '/' . $i . '.part');
        }
        @rmdir(env('UPLOAD_TMP', storage_path('app/upload-tmp')) . '/' . $session->id);

        return response()->json(['ok' => true, 'media_id' => $media->id, 'type' => $type]);
    }
}
