<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\Face;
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

    public function test_people_avatar_fallbacks(): void
    {
        $user = User::factory()->create();
        $media = Media::create([
            'user_id' => $user->id, 'type' => 'photo', 'name' => 'f.jpg', 'size' => 1,
            'sha256' => str_repeat('a', 64), 'original_path' => 'originals/2026/01/f.jpg', 'status' => 'done',
        ]);

        // 1) 有 cover_face_id + thumb_path → 显示 <img> 头像（URL 可访问）
        $p1 = Person::create(['name' => '有图', 'cover_face_id' => null]);
        Face::create(['media_id' => $media->id, 'person_id' => $p1->id, 'thumb_path' => 'derived/faces/2026/01/1.jpg', 'vec' => str_repeat('v', 512)]);
        $p1->update(['cover_face_id' => 1]);
        $resp = $this->actingAs($user)->get('/people')->assertOk();
        $resp->assertSee(route('face.thumb', 1), false);

        // 头像 URL 可访问（文件真实存在于测试媒体根）
        @mkdir(config('photo.media_root') . '/derived/faces/2026/01', 0777, true);
        file_put_contents(config('photo.media_root') . '/derived/faces/2026/01/1.jpg', 'jpegdata');
        $this->actingAs($user)->get('/faces/1/thumb')
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // 2) cover_face_id 为 NULL 但存在最新 face.thumb → 回退显示（存量数据场景）
        $p2 = Person::create(['name' => null]);   // 未命名，无 cover
        Face::create(['media_id' => $media->id, 'person_id' => $p2->id, 'thumb_path' => 'derived/faces/2026/01/2.jpg', 'vec' => str_repeat('w', 512)]);
        file_put_contents(config('photo.media_root') . '/derived/faces/2026/01/2.jpg', 'jpegdata2');
        $resp = $this->actingAs($user)->get('/people')->assertOk();
        $resp->assertSee('/faces/2/thumb', false);   // 回退取到该人物最新人脸缩略图
        $resp->assertSee('未命名人物', false);
        $this->actingAs($user)->get('/faces/2/thumb')->assertOk();

        // 3) 完全无人脸数据 → 问号占位（真实缺图，不伪造）
        $p3 = Person::create(['name' => null]);
        $resp = $this->actingAs($user)->get('/people')->assertOk();
        $this->assertStringContainsString('avatar g4', $resp->getContent());

        // 4) 人物页面永不 500：thumb_path 指向不存在文件时页面仍 200（img 请求才 404）
        $p4 = Person::create(['name' => '坏路径']);
        Face::create(['media_id' => $media->id, 'person_id' => $p4->id, 'thumb_path' => 'derived/faces/nowhere.jpg', 'vec' => str_repeat('u', 512)]);
        $this->actingAs($user)->get('/people')->assertOk();
        $this->actingAs($user)->get('/faces/' . Face::where('thumb_path', 'derived/faces/nowhere.jpg')->value('id') . '/thumb')->assertNotFound();
    }

    public function test_media_show_edge_cases(): void
    {
        $user = User::factory()->create();

        // 1) 完整媒体（有人脸+备注，无视频帧）→ 200，且人脸 person 关系正常加载
        $person = Person::create(['name' => '甲']);
        $media = Media::create([
            'user_id' => $user->id, 'type' => 'photo', 'name' => 'full.jpg', 'size' => 1,
            'sha256' => str_repeat('8', 64), 'original_path' => 'originals/2026/01/full.jpg',
            'status' => 'done', 'thumb_path' => 'derived/thumbs/full.jpg',
        ]);
        MediaNote::create(['media_id' => $media->id, 'title' => 'T', 'edit_state' => 'ai_draft']);
        Face::create(['media_id' => $media->id, 'person_id' => $person->id, 'vec' => str_repeat('x', 512), 'box' => '[0,0,1,1]']);
        MediaFace::create(['media_id' => $media->id, 'person_id' => $person->id, 'face_id' => 1]);

        $resp = $this->actingAs($user)->get("/media/{$media->id}")->assertOk();
        $resp->assertSee('甲');                       // 人脸关联人物名称随 eager load 正常显示

        // 2) 缺失可选关系（无 note/frames/people/tags）与缺失派生文件（thumb/cover 全空）→ 仍 200
        $bare = Media::create([
            'user_id' => $user->id, 'type' => 'video', 'name' => 'bare.mp4', 'size' => 1,
            'sha256' => str_repeat('9', 64), 'original_path' => 'originals/2026/01/bare.mp4',
            'status' => 'done', 'playable' => false,
        ]);
        $this->actingAs($user)->get("/media/{$bare->id}")->assertOk();

        // 3) 缩略图路由对无派生文件的媒体 → 404（不 500）
        $this->actingAs($user)->get("/media/{$bare->id}/thumb")->assertNotFound();

        // 4) 不存在的媒体 → 404
        $this->actingAs($user)->get('/media/999999')->assertNotFound();

        // 5) 未登录 → 重定向登录
        auth()->logout();
        $this->get("/media/{$media->id}")->assertRedirect(route('login'));
    }

    public function test_people_rename_flow(): void
    {
        $user = User::factory()->create();
        $person = Person::create(['name' => null]);          // 未命名人物
        $media = Media::create([
            'user_id' => $user->id, 'type' => 'photo', 'name' => 'p.jpg', 'size' => 1,
            'sha256' => str_repeat('7', 64), 'original_path' => 'originals/2026/01/p.jpg', 'status' => 'done',
        ]);
        MediaFace::create(['media_id' => $media->id, 'person_id' => $person->id, 'face_id' => 1]);

        // 1) 列表页显示默认未命名 + 命名入口
        $resp = $this->actingAs($user)->get('/people')->assertOk();
        $resp->assertSee('未命名人物 #' . $person->id);
        $resp->assertSee('命名');

        // 2) 详情页可访问（编辑入口）
        $this->actingAs($user)->get("/people/{$person->id}")->assertOk()
            ->assertSee('重命名');

        // 3) 重命名成功（PATCH + CSRF）
        $this->actingAs($user)->patch("/people/{$person->id}/rename", ['name' => '宝宝'])
            ->assertRedirect(route('people'));
        $this->assertDatabaseHas('people', ['id' => $person->id, 'name' => '宝宝']);

        // 4) 关联不变：media_faces 仍指向同一 person_id，媒体仍在人物相册
        $this->assertDatabaseHas('media_faces', ['media_id' => $media->id, 'person_id' => $person->id]);
        $this->actingAs($user)->get("/albums/person/{$person->id}")->assertOk();

        // 5) 空名称失败
        $this->actingAs($user)->from("/people/{$person->id}")
            ->patch("/people/{$person->id}/rename", ['name' => ''])
            ->assertSessionHasErrors('name');
        $this->assertDatabaseHas('people', ['id' => $person->id, 'name' => '宝宝']); // 名称未被清空

        // 6) 空白名称失败
        $this->actingAs($user)->patch("/people/{$person->id}/rename", ['name' => '   '])
            ->assertSessionHasErrors('name');

        // 7) 超长名称（51 字）失败
        $this->actingAs($user)->patch("/people/{$person->id}/rename", ['name' => str_repeat('长', 51)])
            ->assertSessionHasErrors('name');

        // 8) 未登录拒绝（先登出再请求，登录保护生效）
        auth()->logout();
        $this->patch("/people/{$person->id}/rename", ['name' => 'hack'])
            ->assertRedirect(route('login'));
        $this->assertDatabaseHas('people', ['id' => $person->id, 'name' => '宝宝']);

        // 9) JSON 重命名成功（移动端 fetch 场景）
        $this->actingAs($user)->patchJson("/people/{$person->id}/rename", ['name' => '宝宝宝贝'])
            ->assertOk()->assertJson(['ok' => true, 'id' => $person->id, 'name' => '宝宝宝贝']);

        // 10) 重命名后媒体关联仍指向同一 person_id
        $this->assertDatabaseHas('media_faces', ['media_id' => $media->id, 'person_id' => $person->id]);
        $media->refresh();
        $this->assertTrue($media->people->contains($person->id));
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
