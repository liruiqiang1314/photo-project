<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\MediaFace;
use App\Models\MediaNote;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthAndNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_and_failure(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret123')]);

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(); // 失败

        $this->post('/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertRedirect(route('vr')); // 成功进入默认入口

        $this->assertAuthenticated();
    }

    public function test_default_entry_is_vr(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertRedirect(route('vr'));
        $this->actingAs($user)->get('/vr')->assertOk()->assertSee('vrstage');
    }

    public function test_upload_page_has_working_wiring(): void
    {
        $user = User::factory()->create();
        $resp = $this->actingAs($user)->get('/upload')->assertOk();

        // 前端接线关键点回归（曾因行元素引用丢失导致队列卡在"准备中/0%"）
        $html = $resp->getContent();
        $this->assertStringContainsString('id="files"', $html);                 // 文件选择事件绑定目标
        $this->assertStringContainsString('id="queue"', $html);                // 队列容器
        $this->assertStringContainsString("getElementById('files').addEventListener", $html); // 自动启动上传
        $this->assertStringContainsString('const row=holder.firstElementChild', $html);       // 行引用修复（卡 0% 根因）
        $this->assertStringContainsString('setRow(row', $html);                // 进度/状态更新作用于正确的行
        $this->assertStringContainsString("fetch('/uploads/init'", $html);     // 分片请求真实发出
        $this->assertStringContainsString('/uploads/${sid}/chunk/', $html);    // 分片 PUT
        $this->assertStringContainsString('/uploads/${sid}/complete', $html);  // 完成
        $this->assertStringContainsString('失败：', $html);                     // 失败状态可见
        $this->assertStringContainsString('csrf-token', $html);                // CSRF token 可用
    }

    public function test_note_save_and_confirm_flow(): void
    {
        $user = User::factory()->create();
        $media = Media::create([
            'user_id' => $user->id, 'type' => 'photo', 'name' => 'a.jpg', 'size' => 1,
            'sha256' => str_repeat('1', 64), 'original_path' => 'originals/2026/01/x.jpg', 'status' => 'done',
        ]);
        MediaNote::create(['media_id' => $media->id, 'title' => $media->name, 'edit_state' => 'ai_draft']);

        // 保存备注 → 状态自动 ai_draft → editing
        $this->actingAs($user)->post("/media/{$media->id}/note", [
            'title' => '宝宝第一次站稳', 'body' => '全家人都在鼓掌', 'location' => '杭州 · 家',
            'people_note' => '宝宝：第一次站立', 'tags' => '里程碑, 家庭日常',
        ])->assertRedirect();

        $note = $media->note()->first();
        $this->assertEquals('宝宝第一次站稳', $note->title);
        $this->assertEquals('editing', $note->edit_state);
        $this->assertEqualsCanonicalizing(['里程碑', '家庭日常'], $media->tags()->pluck('name')->all());

        // 确认
        $this->actingAs($user)->post("/media/{$media->id}/note", ['edit_state' => 'confirmed'])
            ->assertRedirect();
        $this->assertEquals('confirmed', $media->note()->first()->edit_state);

        // 备注 JSON（阅读器弹层）
        $this->actingAs($user)->getJson("/media/{$media->id}/note")
            ->assertOk()->assertJsonFragment(['title' => '宝宝第一次站稳']);
    }

    public function test_people_link_all_persons_of_video(): void
    {
        $user = User::factory()->create();
        $media = Media::create([
            'user_id' => $user->id, 'type' => 'video', 'name' => 'v.mp4', 'size' => 1,
            'sha256' => str_repeat('2', 64), 'original_path' => 'originals/2026/01/v.mp4', 'status' => 'done',
        ]);
        $p1 = Person::create(['name' => '宝宝']);
        $p2 = Person::create(['name' => '老婆']);
        foreach ([$p1, $p2] as $p) {
            MediaFace::create(['media_id' => $media->id, 'person_id' => $p->id, 'face_id' => 1]);
        }
        $this->assertEqualsCanonicalizing([$p1->id, $p2->id], $media->people()->pluck('people.id')->all());
    }
}
