#!/usr/bin/env bash
# 一键初始化/重启脚本：构建、启动、迁移、种子管理员
set -e
cd "$(dirname "$0")/.."
[ -f backend/.env ] || { cp backend/.env.example backend/.env; echo "已创建 backend/.env，请修改密码后再运行"; exit 1; }
docker compose up -d --build
docker compose exec -T php php artisan key:generate --force -q || true
docker compose exec -T php php artisan migrate --force
docker compose exec -T php php artisan db:seed --force
echo "✅ 启动完成：http://localhost:${APP_PORT:-8000}"
