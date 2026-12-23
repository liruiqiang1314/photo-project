<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        // 测试用媒体根目录
        $dir = storage_path('framework/testing/media');
        @mkdir($dir . '/originals', 0777, true);
        @mkdir(storage_path('framework/testing/tmp'), 0777, true);
        config()->set('app.test_media_root', $dir);
        putenv('MEDIA_ROOT=' . $dir);
        putenv('UPLOAD_TMP=' . storage_path('framework/testing/tmp'));
        config()->set('photo.chunk_size_mb', 1); // 本测试用 1MB 分片便于构造边界
    }

    protected function tearDown(): void
    {
        foreach (glob(storage_path('framework/testing/media/originals/*/*/*')) ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    public function test_upload_init_chunk_complete_creates_media_and_task(): void
    {
        $content = str_repeat('A', 1000);
        $sha = hash('sha256', $content);

        // 1) init
        $res = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'test.jpg', 'size' => strlen($content), 'sha256' => $sha,
        ]);
        $res->assertOk()->assertJson(['duplicate' => false]);
        $sid = $res->json('session_id');
        $this->assertEquals(1, $res->json('total_chunks'));

        // 2) chunk（原始二进制，显式 Content-Length）
        $res = $this->actingAs($this->admin)->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => strlen($content)], $content);
        $res->assertOk()->assertJson(['received' => 1]);

        // 3) status（断点续传查询）
        $this->actingAs($this->admin)->getJson("/uploads/{$sid}/status")
            ->assertOk()->assertJson(['received' => [0]]);

        // 4) complete → media + ai_task
        $res = $this->actingAs($this->admin)->postJson("/uploads/{$sid}/complete");
        $res->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('media', ['sha256' => $sha, 'type' => 'photo', 'status' => 'pending']);
        $this->assertDatabaseHas('ai_tasks', ['media_id' => Media::first()->id, 'status' => 'pending']);

        // 5) 再次 init 同内容 → 重复检测
        $res = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'copy.jpg', 'size' => strlen($content), 'sha256' => $sha,
        ]);
        $res->assertOk()->assertJson(['duplicate' => true, 'media_id' => Media::first()->id]);
    }

    public function test_complete_rejects_missing_chunks(): void
    {
        $sha = str_repeat('a', 64);
        $res = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'big.mp4', 'size' => 1024 * 1024 * 6, 'sha256' => $sha, // 6MB → 2 片
        ]);
        $sid = $res->json('session_id');
        // 只传第 0 片
        $this->actingAs($this->admin)->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024], str_repeat('B', 1024));
        $this->actingAs($this->admin)->postJson("/uploads/{$sid}/complete")
            ->assertStatus(409)->assertJson(['error' => 'missing_chunks']);
        $this->assertDatabaseMissing('media', ['sha256' => $sha]);
    }

    public function test_guest_cannot_access(): void
    {
        $this->get('/timeline')->assertRedirect('/login');
        $this->postJson('/uploads/init', ['name' => 'x', 'size' => 1, 'sha256' => str_repeat('0', 64)])
            ->assertUnauthorized();
    }

    public function test_chunk_size_limits_are_enforced(): void
    {
        // 会话：2.5MB 文件，chunk_size 1MB → 3 片（1MB, 1MB, 0.5MB）
        $size = 1024 * 1024 * 2 + 512 * 1024;
        $sha = str_repeat('c', 64);
        $res = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'edges.bin', 'size' => $size, 'sha256' => $sha,
        ]);
        $sid = $res->json('session_id');
        $this->assertEquals(3, $res->json('total_chunks'));

        // 正常片：1MB 整（应接受）
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024 * 1024], str_repeat('D', 1024 * 1024))
            ->assertOk();

        // 超额片：1MB + 1 字节（应 413，且分片文件不留残留）
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/1", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024 * 1024 + 1], str_repeat('E', 1024 * 1024 + 1))
            ->assertStatus(413);
        $this->assertDatabaseMissing('media_chunks', ['upload_session_id' => (int) $sid, 'chunk_index' => 1]);

        // 最后一片：允许小于等于剩余 0.5MB
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/2", [], [], [], ['HTTP_CONTENT_LENGTH' => 512 * 1024], str_repeat('F', 512 * 1024))
            ->assertOk();

        // 最后一片超额：0.5MB + 1 字节（应 413）
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/2", [], [], [], ['HTTP_CONTENT_LENGTH' => 512 * 1024 + 1], str_repeat('F', 512 * 1024 + 1))
            ->assertStatus(413);
    }

    public function test_chunk_requires_content_length(): void
    {
        // 缺失 Content-Length（chunked transfer 等）→ 411，请求体绝不读入内存
        $sha = str_repeat('e', 64);
        $sid = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'nolen.bin', 'size' => 1024, 'sha256' => $sha,
        ])->json('session_id');

        $resp = $this->actingAs($this->admin)->call(
            'PUT', "/uploads/{$sid}/chunk/0", [], [], [],
            ['HTTP_TRANSFER_ENCODING' => 'chunked'], // 无 Content-Length
            'payload-without-length'
        );
        $resp->assertStatus(411);

        // 非数字 Content-Length → 411
        $this->actingAs($this->admin)->call(
            'PUT', "/uploads/{$sid}/chunk/0", [], [], [],
            ['HTTP_CONTENT_LENGTH' => 'huge'], 'x'
        )->assertStatus(411);

        // 未产生分片记录（请求体未消费）
        $this->assertDatabaseMissing('media_chunks', ['upload_session_id' => (int) $sid]);
    }

    public function test_media_file_range_handling(): void
    {
        // 准备一个已入库媒体（内容 10 字节）
        $content = 'ABCDEFGHIJ';
        $sha = hash('sha256', $content);
        $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'range.txt', 'size' => strlen($content), 'sha256' => $sha,
        ]);
        $sid = \App\Models\UploadSession::where('sha256', $sha)->first()->id;
        $this->actingAs($this->admin)->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => 10], $content);
        $mediaId = $this->actingAs($this->admin)->postJson("/uploads/{$sid}/complete")->json('media_id');

        // 正常区间
        $resp = $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=2-5']);
        $resp->assertStatus(206);
        $this->assertEquals('CDEF', $resp->streamedContent());
        $this->assertEquals('bytes 2-5/10', $resp->headers->get('Content-Range'));

        // 开区间到末尾
        $resp = $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=7-']);
        $resp->assertStatus(206);
        $this->assertEquals('HIJ', $resp->streamedContent());
        $this->assertEquals('bytes 7-9/10', $resp->headers->get('Content-Range'));

        // 后缀区间 bytes=-3
        $resp = $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=-3']);
        $resp->assertStatus(206);
        $this->assertEquals('HIJ', $resp->streamedContent());

        // start 越界（size=10，start=10）→ 416 + bytes */10
        $resp = $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=10-']);
        $resp->assertStatus(416);
        $this->assertEquals('bytes */10', $resp->headers->get('Content-Range'));

        // 反向区间 start>end → 416
        $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=5-2'])
            ->assertStatus(416);

        // start 越界的闭区间 → 416
        $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file", [], [], [], ['HTTP_RANGE' => 'bytes=99-100'])
            ->assertStatus(416);

        // 无 Range → 200 全量
        $resp = $this->actingAs($this->admin)->call('GET', "/media/{$mediaId}/file");
        $resp->assertStatus(200);
        $this->assertEquals('ABCDEFGHIJ', $resp->streamedContent());
    }

    public function test_retry_same_chunk_overwrites_not_appends(): void
    {
        // 断点重试语义：同一 index 重复上传必须覆盖而非追加，否则最终 sha256 必然失败。
        // 纯 HTTP 流程 + 数据库断言，不直接访问磁盘路径，避免测试/容器挂载路径干扰。
        $size = 1024 * 1024 * 2; // 2MB，1MB 分片 → 2 片
        $c0 = str_repeat('A', 1024 * 1024);
        $c1 = str_repeat('B', 1024 * 1024);
        $sha = hash('sha256', $c0 . $c1); // 真实内容哈希，服务端 complete 会复核
        $sid = $this->actingAs($this->admin)->postJson('/uploads/init', [
            'name' => 'retry.bin', 'size' => $size, 'sha256' => $sha,
        ])->json('session_id');

        // 同一 index 传两次（模拟网络抖动重试）
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024 * 1024], $c0)
            ->assertOk();
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024 * 1024], $c0)
            ->assertOk();

        // 重试后分片记录大小不变（若为追加会变成 2MB），且 received 不重复
        $chunkSize = \App\Models\MediaChunk::where('upload_session_id', $sid)->where('chunk_index', 0)->value('size');
        $this->assertEquals(1024 * 1024, $chunkSize);
        $this->actingAs($this->admin)->getJson("/uploads/{$sid}/status")
            ->assertOk()->assertJson(['received' => [0]]);

        // 传完剩余分片并 complete：若 chunk0 被追加，拼装文件将超源大小并 sha_mismatch
        $this->actingAs($this->admin)
            ->call('PUT', "/uploads/{$sid}/chunk/1", [], [], [], ['HTTP_CONTENT_LENGTH' => 1024 * 1024], $c1)
            ->assertOk();
        $this->actingAs($this->admin)->postJson("/uploads/{$sid}/complete")
            ->assertOk()->assertJson(['ok' => true]);

        // 入库记录的 size == 宣称大小（追加的话 sha 校验会在 complete 直接失败）
        $media = \App\Models\Media::where('sha256', $sha)->first();
        $this->assertNotNull($media);
        $this->assertEquals($size, $media->size);
    }
}
