<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 媒体主表：原文件按 日期/sha256 管理，派生文件路径单列（分离）
        Schema::create('media', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->index();
            $t->enum('type', ['photo', 'video']);
            $t->string('name');                       // 原始文件名
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->string('sha256', 64)->unique();       // 内容哈希：去重 + 原文件目录管理
            $t->string('original_path');              // originals/YYYY/MM/<sha>.<ext>（只写一次）
            $t->string('thumb_path')->nullable();     // derived/thumbs/...
            $t->string('cover_path')->nullable();     // derived/covers/...
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->unsignedInteger('duration_sec')->nullable();
            $t->boolean('playable')->default(false);  // MP4 H.264 可在线播放
            $t->decimal('gps_lat', 10, 6)->nullable();
            $t->decimal('gps_lng', 10, 6)->nullable();
            $t->dateTime('taken_at')->nullable()->index();
            $t->enum('status', ['pending', 'processing', 'done', 'failed'])->default('pending')->index();
            $t->dateTime('processed_at')->nullable();
            $t->timestamps();
        });

        // 断点续传：上传会话
        Schema::create('upload_sessions', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->index();
            $t->string('name');
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->unsignedInteger('chunk_size');        // 字节
            $t->enum('status', ['pending', 'completed', 'abandoned'])->default('pending')->index();
            $t->unsignedBigInteger('media_id')->nullable();
            $t->timestamps();
        });

        // 断点续传：已收分片记录
        Schema::create('media_chunks', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('upload_session_id')->index();
            $t->unsignedBigInteger('chunk_index');
            $t->unsignedBigInteger('size')->default(0);
            $t->timestamps();
            $t->unique(['upload_session_id', 'chunk_index']);
        });

        // 人物（人脸聚类结果，NULL=未命名）
        Schema::create('people', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('name')->nullable();
            $t->unsignedBigInteger('cover_face_id')->nullable();
            $t->timestamps();
        });

        // 人脸：特征向量 BLOB + 框 + 可选帧
        Schema::create('faces', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->index();
            $t->unsignedBigInteger('frame_id')->nullable();   // 照片为 NULL，视频帧必填
            $t->unsignedBigInteger('person_id')->nullable()->index();
            $t->binary('vec');                                // 512 float32
            $t->string('box', 64)->nullable();
            $t->string('thumb_path')->nullable();             // derived/faces/...
            $t->timestamps();
        });

        // 媒体↔人物关联（视频：任一帧出现即关联）
        Schema::create('media_faces', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->index();
            $t->unsignedBigInteger('person_id')->index();
            $t->unsignedBigInteger('face_id');
            $t->unsignedBigInteger('frame_id')->nullable();
            $t->timestamps();
            $t->unique(['media_id', 'person_id', 'face_id']);
        });

        // 视频自适应抽帧
        Schema::create('video_frames', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->index();
            $t->unsignedInteger('frame_index');
            $t->unsignedInteger('seconds');
            $t->string('path');                                // derived/frames/...
            $t->enum('source', ['base', 'scene', 'reanalysis'])->default('base');
            $t->timestamps();
        });

        // 照片/视频备注（AI 草稿 → 人工确认）
        Schema::create('media_notes', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->unique();
            $t->string('title')->nullable();
            $t->text('body')->nullable();
            $t->string('location')->nullable();
            $t->string('people_note')->nullable();            // 人物说明文字
            $t->enum('edit_state', ['ai_draft', 'editing', 'confirmed'])->default('ai_draft');
            $t->timestamps();
        });

        Schema::create('tags', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('name')->unique();
            $t->timestamps();
        });

        Schema::create('media_tags', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->index();
            $t->unsignedBigInteger('tag_id')->index();
            $t->timestamps();
            $t->unique(['media_id', 'tag_id']);
        });

        // 处理任务队列（database driver：PHP 写入，单 Worker 串行认领）
        Schema::create('ai_tasks', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('media_id')->index();
            $t->string('kind', 30)->default('analyze');
            $t->enum('status', ['pending', 'running', 'done', 'failed'])->default('pending')->index();
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('claimed_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });

        // 注意：sessions/cache/jobs 系列表由 Laravel 默认迁移（0001_01_01_*）创建，此处不再重复
    }

    public function down(): void
    {
        foreach (['ai_tasks','media_tags','tags','media_notes','video_frames','media_faces',
                  'faces','people','media_chunks','upload_sessions','media'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
