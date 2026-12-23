<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 核心业务表（幂等安全版）。
 *
 * 背景：早期版本该迁移在 MySQL 上失败（Table 'media' already exists），失败后 Laravel 不记录
 * migrations 行，留下"半建好"的残表；再次 migrate 直接撞 42S01。
 *
 * 本版策略：每张表先 hasTable()，缺列再补列 —— 可在"全新库 / 半残库 / 完整旧库"三种状态安全执行，
 * 不删除任何已有数据；结构不匹配的旧表（如有）仅补缺列，不做破坏性变更。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- media ----------
        if (!Schema::hasTable('media')) {
            Schema::create('media', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('user_id')->index();
                $t->enum('type', ['photo', 'video']);
                $t->string('name');
                $t->string('mime', 100)->nullable();
                $t->unsignedBigInteger('size')->default(0);
                $t->string('sha256', 64);
                $t->string('original_path');
                $t->string('thumb_path')->nullable();
                $t->string('cover_path')->nullable();
                $t->unsignedInteger('width')->nullable();
                $t->unsignedInteger('height')->nullable();
                $t->unsignedInteger('duration_sec')->nullable();
                $t->boolean('playable')->default(false);
                $t->decimal('gps_lat', 10, 6)->nullable();
                $t->decimal('gps_lng', 10, 6)->nullable();
                $t->dateTime('taken_at')->nullable()->index();
                $t->enum('status', ['pending', 'processing', 'done', 'failed'])->default('pending')->index();
                $t->dateTime('processed_at')->nullable();
                $t->timestamps();
            });
            // sha256 唯一索引单独加（旧库可能已有同名索引，命名保持一致）
            try {
                Schema::table('media', fn (Blueprint $t) => $t->unique('sha256', 'media_sha256_unique'));
            } catch (\Throwable) {
            }
        } else {
            // 兼容升级：旧 media 表补缺列（幂等）
            $this->addColumnsIfMissing('media', [
                'mime' => fn (Blueprint $t) => $t->string('mime', 100)->nullable(),
                'cover_path' => fn (Blueprint $t) => $t->string('cover_path')->nullable(),
                'duration_sec' => fn (Blueprint $t) => $t->unsignedInteger('duration_sec')->nullable(),
                'playable' => fn (Blueprint $t) => $t->boolean('playable')->default(false),
                'gps_lat' => fn (Blueprint $t) => $t->decimal('gps_lat', 10, 6)->nullable(),
                'gps_lng' => fn (Blueprint $t) => $t->decimal('gps_lng', 10, 6)->nullable(),
            ]);
            $this->addIndexIfMissing('media', 'taken_at', fn (Blueprint $t) => $t->index('taken_at'));
            $this->addIndexIfMissing('media', 'status', fn (Blueprint $t) => $t->index('status'));
        }

        // ---------- upload_sessions ----------
        if (!Schema::hasTable('upload_sessions')) {
            Schema::create('upload_sessions', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('user_id')->index();
                $t->string('name');
                $t->unsignedBigInteger('size');
                $t->string('sha256', 64);
                $t->unsignedInteger('chunk_size');
                $t->enum('status', ['pending', 'completed', 'abandoned'])->default('pending')->index();
                $t->unsignedBigInteger('media_id')->nullable();
                $t->timestamps();
            });
        } else {
            $this->addColumnsIfMissing('upload_sessions', [
                'media_id' => fn (Blueprint $t) => $t->unsignedBigInteger('media_id')->nullable(),
            ]);
        }

        // ---------- media_chunks ----------
        if (!Schema::hasTable('media_chunks')) {
            Schema::create('media_chunks', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('upload_session_id')->index();
                $t->unsignedBigInteger('chunk_index');
                $t->unsignedBigInteger('size')->default(0);
                $t->timestamps();
                $t->unique(['upload_session_id', 'chunk_index']);
            });
        }

        // ---------- people ----------
        if (!Schema::hasTable('people')) {
            Schema::create('people', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('name')->nullable();
                $t->unsignedBigInteger('cover_face_id')->nullable();
                $t->timestamps();
            });
        }

        // ---------- faces ----------
        if (!Schema::hasTable('faces')) {
            Schema::create('faces', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('media_id')->index();
                $t->unsignedBigInteger('frame_id')->nullable();
                $t->unsignedBigInteger('person_id')->nullable()->index();
                $t->binary('vec');
                $t->string('box', 64)->nullable();
                $t->string('thumb_path')->nullable();
                $t->timestamps();
            });
        }

        // ---------- media_faces ----------
        if (!Schema::hasTable('media_faces')) {
            Schema::create('media_faces', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('media_id')->index();
                $t->unsignedBigInteger('person_id')->index();
                $t->unsignedBigInteger('face_id');
                $t->unsignedBigInteger('frame_id')->nullable();
                $t->timestamps();
                $t->unique(['media_id', 'person_id', 'face_id']);
            });
        }

        // ---------- video_frames ----------
        if (!Schema::hasTable('video_frames')) {
            Schema::create('video_frames', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('media_id')->index();
                $t->unsignedInteger('frame_index');
                $t->unsignedInteger('seconds');
                $t->string('path');
                $t->enum('source', ['base', 'scene', 'reanalysis'])->default('base');
                $t->timestamps();
            });
        } else {
            // 兼容升级：若旧库 video_frames 缺 source 列则补
            $this->addColumnsIfMissing('video_frames', [
                'source' => fn (Blueprint $t) => $t->enum('source', ['base', 'scene', 'reanalysis'])->default('base'),
            ]);
        }

        // ---------- media_notes ----------
        if (!Schema::hasTable('media_notes')) {
            Schema::create('media_notes', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('media_id');
                $t->string('title')->nullable();
                $t->text('body')->nullable();
                $t->string('location')->nullable();
                $t->string('people_note')->nullable();
                $t->enum('edit_state', ['ai_draft', 'editing', 'confirmed'])->default('ai_draft');
                $t->timestamps();
            });
            try {
                Schema::table('media_notes', fn (Blueprint $t) => $t->unique('media_id', 'media_notes_media_id_unique'));
            } catch (\Throwable) {
            }
        } else {
            $this->addColumnsIfMissing('media_notes', [
                'location' => fn (Blueprint $t) => $t->string('location')->nullable(),
                'people_note' => fn (Blueprint $t) => $t->string('people_note')->nullable(),
            ]);
        }

        // ---------- tags / media_tags ----------
        if (!Schema::hasTable('tags')) {
            Schema::create('tags', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('name');
                $t->timestamps();
            });
            try {
                Schema::table('tags', fn (Blueprint $t) => $t->unique('name', 'tags_name_unique'));
            } catch (\Throwable) {
            }
        }
        if (!Schema::hasTable('media_tags')) {
            Schema::create('media_tags', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('media_id')->index();
                $t->unsignedBigInteger('tag_id')->index();
                $t->timestamps();
                $t->unique(['media_id', 'tag_id']);
            });
        }

        // ---------- ai_tasks ----------
        if (!Schema::hasTable('ai_tasks')) {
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
        }
    }

    public function down(): void
    {
        // down() 保持标准 drop（回滚是显式操作）；升级脚本才负责安全清理
        foreach (['ai_tasks', 'media_tags', 'tags', 'media_notes', 'video_frames', 'media_faces',
            'faces', 'people', 'media_chunks', 'upload_sessions', 'media'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }

    /** 幂等补列 */
    private function addColumnsIfMissing(string $table, array $cols): void
    {
        $missing = [];
        foreach ($cols as $name => $fn) {
            if (!Schema::hasColumn($table, $name)) {
                $missing[$name] = $fn;
            }
        }
        if (!$missing) {
            return;
        }
        Schema::table($table, function (Blueprint $t) use ($missing) {
            foreach ($missing as $name => $fn) {
                $fn($t);
            }
        });
    }

    /** 幂等补索引（MySQL/SQLite 通用：查索引是否存在） */
    private function addIndexIfMissing(string $table, string $column, \Closure $fn): void
    {
        try {
            $indexes = Schema::getIndexListing($table);
        } catch (\Throwable) {
            $indexes = [];
        }
        // 命中常见命名之一即视为存在
        foreach ($indexes as $ix) {
            if (str_contains($ix, $column)) {
                return;
            }
        }
        try {
            Schema::table($table, $fn);
        } catch (\Throwable) {
        }
    }
};
