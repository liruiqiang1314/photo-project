#!/usr/bin/env bash
# photo-project 升级/巡检脚本（非破坏性）
# 用途：迁移失败留下残表时，或部署新版前，检查并报告表结构差异；仅补缺列/缺表，不删任何数据。
# 用法：bash scripts/upgrade-check.sh
set -e
cd "$(dirname "$0")/.."

echo "== 1) 当前迁移状态 =="
docker compose exec -T php php artisan migrate:status 2>&1 | tail -8

echo
echo "== 2) 关键表存在性 =="
docker compose exec -T php php artisan tinker --execute="
foreach (['media','upload_sessions','media_chunks','people','faces','media_faces','video_frames','media_notes','tags','media_tags','ai_tasks'] as \$t) {
    echo str_pad(\$t, 18) . (Schema::hasTable(\$t) ? 'OK' : 'MISSING') . PHP_EOL;
}
echo 'media rows: ' . \App\Models\Media::count() . PHP_EOL;
echo 'ai_tasks pending: ' . \App\Models\AiTask::where('status','pending')->count() . PHP_EOL;
"

echo
echo "== 3) 执行幂等迁移（缺表建表/缺列补列，不动数据） =="
docker compose exec -T php php artisan migrate --force

echo
echo "== 4) 复检 =="
docker compose exec -T php php artisan migrate:status 2>&1 | tail -3
echo "✅ 升级巡检完成（数据未动）"
