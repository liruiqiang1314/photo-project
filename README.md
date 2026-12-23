# photo-project · 私人照片/视频库

自托管照片库：批量上传（分片/断点续传/去重）→ 单 Worker 串行处理（EXIF/缩略图/FFmpeg/人脸聚类/视频自适应抽帧）→ 时间线/人物/全景漫游浏览。第一版功能优先。

## 架构（2核4G 验证预算）

```
浏览器 ─ HTTPS ─ nginx:80 ─ php-fpm (Laravel 12, PHP 8.4) ─ MySQL 8.4（仅内网）
                                        └─ aiworker (Python)：ai_tasks 表为 database 队列，单 Worker 串行
数据卷 ./data/：mysql/ · media/originals(只写一次) + media/derived(可重建) · upload-tmp/ · models/(人脸模型缓存)
```

- **队列**：`QUEUE_CONNECTION=database`；处理任务存 `ai_tasks` 表，Worker 原子认领（`UPDATE ... WHERE status='pending' LIMIT 1`），同一时刻仅 1 个任务，失败自动重试 3 次。
- **原/派生分离**：`originals/YYYY/MM/<sha256>.<ext>` 只写一次；`derived/{thumbs,covers,frames,faces}/` 可随时重建。备份 = originals + 数据库。

## 本地启动

```bash
cp backend/.env.example backend/.env          # 按需修改密码
docker compose up -d --build
docker compose exec php php artisan key:generate
docker compose exec php php artisan migrate --seed   # 自动创建唯一管理员（ADMIN_EMAIL/ADMIN_PASSWORD）
# 打开 http://localhost:8000 → 登录 → VR全景（默认）/ 时间线（管理）/ 上传
```

Worker 首次运行会自动下载人脸模型（~280MB）到 `./data/models`，之后离线可用。处理进度可在 `ai_tasks` 表查看（`docker compose exec mysql mysql -uphoto -p photo_project -e "select status,count(*) from ai_tasks group by status"`）。

## AI Worker 运行环境与限制（重要，避免联调无限等待）

| 项 | 说明 |
|---|---|
| 模型下载 | InsightFace buffalo_l 约 **280MB**，从 GitHub Releases 下载。**国内网络可能缓慢或超时**；已缓存到宿主机 `./data/models/`（挂载为容器 `/root/.insightface`），容器重建无需重新下载 |
| 模型离线安装 | 若自动下载失败：手动从 `github.com/deepinsight/insightface/releases`（v0.7 `buffalo_l.zip）下载，解压放到 `./data/models/buffalo_l/`，重启 worker 即可 |
| 降级模式 A：停止 Worker | `docker compose stop aiworker` —— **上传、时间线、VR、相册、备注全部正常可用**；媒体停留在 `pending` 状态（无缩略图，显示"处理中"占位块），任务留在队列待处理 |
| 降级模式 B：任务失败隔离 | 单个任务失败自动重试 3 次后标记 `failed`，**不影响其他任务、不影响上传与浏览**；坏文件（如非图片）会被正确标记失败而非卡死队列 |
| 降级模式 C：重新处理 | 修复环境后批量重跑：`UPDATE ai_tasks SET status='pending', attempts=0 WHERE status='failed';`（连同 `UPDATE media SET status='pending' WHERE status='failed';`） |
| 无云端依赖 | 人脸检测/特征/聚类全部本地 CPU（ONNX Runtime），**不调用任何第三方云端人脸 API**；2核4G 上单张照片约 1–2s |
| 性能约束 | 串行单任务；视频抽帧默认 8s 基础间隔 + 场景补帧，封顶 120 帧（`FRAME_INTERVAL`/`MAX_FRAMES`/`FACE_THRESHOLD` 可调） |
| one-off 调试容器 | 用 `docker compose run --rm aiworker ...` 做验证时**必须配超时**（如 `timeout 60 docker compose run --rm aiworker ...`），用完检查 `docker ps -a --filter name=aiworker-run` 并 `docker rm -f` 清理，避免验证容器常驻占用 CPU/内存（2核4G 上多一个 InsightFace 进程可能挤占处理资源） |
| 首跑预期 | 8400 张历史照片全量回溯约 3–6 小时，建议过夜执行 |

**联调建议**：若模型下载阻塞，先 `docker compose stop aiworker` 验证主流程（上传/浏览/备注），环境就绪后再启动 worker 补处理。

## 安全（公网私有部署）

- 全站登录后才可访问；媒体文件不在公开目录，经认证后的控制器流式输出（Range 支持视频拖动）
- MySQL **无对外端口映射**，仅容器网络内可达
- 登录限流（IP+邮箱 5 次/分钟，登录成功自动清零失败计数）、CSRF 全表单/请求启用、上传 sha256 服务端校验
- **分片大小限制**：分片接口强制要求合法 `Content-Length` —— 缺失（含 chunked transfer）或非数字返回 **411**，在读任何请求体之前拒绝（超大 body 永不进内存）；超量返回 413（普通片超 `chunk_size`、最后一片超剩余量）；**单分片整体读入内存有界**（≤chunk_size），整文件从不整体入内存；**同一分片重试为覆盖写（wb）而非追加**，重试不会破坏最终 sha256；nginx `client_max_body_size 16M` 与单分片上限联动（调大 `CHUNK_SIZE_MB` 时需同步调大 nginx 限额）；单文件总上限 `MAX_UPLOAD_GB`（默认 20GB）
- 安全响应头：X-Frame-Options DENY / nosniff / noindex / HSTS(HTTPS 下)

## 公网部署（HTTPS）

1. 云服务器放行 80/443（安全组/防火墙），SSH 改密钥登录并禁用密码（`PasswordAuthentication no`）
2. 域名 A 记录指向服务器 IP
3. 用 Caddy 或 Certbot 挂 HTTPS：
   - Caddy（最省事）：`caddy` 服务反代 `nginx:80`，自动签发 Let's Encrypt
   - Nginx 手动：certbot --nginx，证书续期自动
4. `backend/.env` 设置 `APP_URL=https://你的域名`、强密码 `ADMIN_PASSWORD`、`APP_DEBUG=false`
5. 首次部署：`git clone → cp .env.example .env → docker compose up -d --build → key:generate → migrate --seed`

## 备份与恢复

```bash
# 备份（建议 cron 每日）：数据库 + 原文件 + 人脸索引
docker compose exec mysql sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" photo_project' > backup/db-$(date +%F).sql
tar czf backup/media-$(date +%F).tgz data/media/originals          # 原文件（必须）
tar czf backup/derived-$(date +%F).tgz data/media/derived          # 可选：派生文件（可重建）
# 人脸索引即 faces 表的 vec 字段（含在上面 SQL 备份中）

# 恢复
docker compose up -d mysql
cat backup/db-YYYY-MM-DD.sql | docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" photo_project'
tar xzf backup/media-YYYY-MM-DD.tgz -C data/
docker compose up -d
# 若未备份 derived：清空 media.thumb_path 等后重跑 —— UPDATE media SET status='pending',thumb_path=NULL;
#   再 INSERT INTO ai_tasks(media_id,kind,status) SELECT id,'analyze','pending' FROM media;
```

## 测试与验收

```bash
docker compose exec php php artisan test                 # 功能测试（登录/上传/断点/去重/备注/人物关联）
bash scripts/acceptance.sh http://localhost:8000         # 端到端验收（需服务已启动）
```

## 原型

`prototype/` 保留静态原型：`library-vr.html`（全景漫游，本期已接入真实数据为 `/vr`）、`library-3d-premium.html`（GLB 高质感 3D 备用）、2D 动线、后端设计图表（`prototype/backend.html`）。资产来源与许可见 `prototype/assets/*/ASSETS.md`（Poly Haven 实拍全景，CC0）。

## 已知限制（第一版）

- 人脸聚类精度未经真实照片验证（当前仅程序化测试图），阈值 0.68 需真实数据调优
- HEIC 等部分格式无缩略图（保留原文件可下载）；非 H.264 MP4 不在线播放
- VR 全景已改用 Poly Haven 真实实拍全景（CC0，2048×1024 equirectangular，来源与许可见 `backend/public/proto-assets/pano/ASSETS.md`）
- 视频抽帧场景检测阈值固定 0.35、基础间隔 8s（环境变量可调）
