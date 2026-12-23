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
        $_ENV['MEDIA_ROOT'] = $dir;
        $_ENV['UPLOAD_TMP'] = storage_path('framework/testing/tmp');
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

        // 2) chunk（原始二进制）
        $res = $this->actingAs($this->admin)->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], [], $content);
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
        $this->actingAs($this->admin)->call('PUT', "/uploads/{$sid}/chunk/0", [], [], [], [], str_repeat('B', 1024));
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
}
