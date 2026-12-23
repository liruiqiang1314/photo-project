# photo-project 后端设计（原型评审版）

> 状态：原型评审稿，未开始正式开发。
> 技术栈：**PHP 8 + Laravel + MySQL + Docker + Python AI Worker**
> 服务器约束：**2核4G 无 GPU**；队列并发固定为 1（串行）。
> 可视化预览：打开 `prototype/backend.html`（Mermaid 渲染），本文档为源码版。

---

## 1. 系统架构图

```mermaid
flowchart TB
    subgraph Client["客户端（手机公网 / 桌面浏览器）"]
        U["浏览器（HTTPS）"]
    end
    subgraph Host["Docker Host · 2核4G 服务器"]
        subgraph Web["网站容器组"]
            NG["nginx :80/443"]
            PHP["php-fpm (PHP 8) · Laravel<br>上传接收 / 缩略图 / API / 页面"]
            DB[("MySQL 8<br>元数据 + 任务表")]
        end
        subgraph AI["AI Worker 容器（单进程串行）"]
            W["Python Worker<br>ffmpeg 自适应抽帧(5–10s + 场景变化补帧) · InsightFace 人脸 · 聚类"]
        end
        O[("data/originals/YYYY/MM/ 原文件 · 只写一次")]
        D[("data/derived/{thumbs,covers,frames} 派生文件 · 可重建")]
    end
    U -->|HTTPS| NG --> PHP
    PHP --> DB
    W -->|轮询 tasks 表| DB
    W --> O
    W --> D
    PHP --> O
    PHP --> D
    style AI fill:#fff7ed,stroke:#d97706
```

要点：
- **两个应用容器**：网站（nginx+PHP+MySQL）与 AI Worker（Python）。互不调用。
- **通信方式**：MySQL `tasks` 表（PHP 写任务，Python 认领并写回结果）。
- **存储分离**：原文件 `originals/` 只写一次永不修改；派生文件 `derived/` 可随时按规则重建。备份 = originals + 数据库。

## 2. 上传 → 处理完成数据流

```mermaid
sequenceDiagram
    autonumber
    actor U as 用户(手机/桌面)
    participant PHP as Laravel (PHP)
    participant DB as MySQL
    participant FS as 数据卷
    participant W as Python AI Worker

    U->>PHP: 批量选择照片/视频（≥50MB 分片上传）
    PHP->>FS: 写入 originals/YYYY/MM/
    PHP->>DB: INSERT media (sha256, taken_at)
    PHP->>DB: INSERT tasks(thumb)；视频再加 tasks(frames+faces)
    PHP-->>U: 200 已入库，时间线立即可见
    Note over PHP,FS: PHP 阶段：缩略图/封面 → derived/thumbs|covers
    loop 单任务队列 · 串行
        W->>DB: 认领 pending 任务（加锁）
        W->>FS: 读原文件
        alt 视频
            W->>FS: ffmpeg 自适应抽帧 5–10s + 场景变化补帧 → derived/frames/
            W->>DB: 写 video_frames + 每帧人脸关联 persons
        else 照片
            W->>W: 人脸检测 + 特征提取
        end
        W->>DB: 聚类比对(阈值0.68) 新面孔→新建未命名人物
        W->>DB: 任务 done, media.processed_at
    end
```

**视频人物规则**：视频按 **5–10 秒自适应间隔**抽帧（画面稳定时段自动拉长间隔，动静大时加密；**检测到场景变化/新人入镜时自动补帧**），逐帧人脸识别；**每一帧识别到的人物都关联到该视频**（及该帧）。关键片段可事后**触发高精度重分析**（对该片段用更密间隔重跑识别，结果并入帧表，帧带 `source` 标记：base / scene_change / reanalysis）。用户在人物页能看到"某人出现过的所有视频"，详情页可见抽帧时间轴与逐帧标注。

## 3. 核心数据模型（ER）

```mermaid
erDiagram
    users ||--o{ media : uploads
    media ||--o{ faces : has
    media ||--o{ video_frames : "视频自适应抽帧"
    video_frames ||--o{ faces : "帧内人脸"
    faces }o--o{ persons : person_face
    media ||--o{ tasks : spawns

    media {
        bigint id PK
        int user_id FK
        string type "photo|video"
        string original_path
        string sha256 UK
        datetime taken_at
        int duration_sec
        string status
        datetime processed_at
    }
    video_frames {
        bigint id PK
        bigint media_id FK
        int frame_index
        int seconds
        string source "base|scene_change|reanalysis"
        string thumb_path
    }
    faces {
        bigint id PK
        bigint media_id FK
        bigint frame_id FK "照片为NULL"
        string vector "512维"
        string box
    }
    persons {
        bigint id PK
        string name "NULL=未命名"
    }
    tasks {
        bigint id PK
        bigint media_id FK
        string kind "thumb|frames|faces"
        string status "pending|running|done|failed"
        string worker_lock
        text last_error
    }
```

## 4. 模块边界

| 模块 | 职责 | 明确不做 |
|---|---|---|
| Laravel（PHP 容器） | 路由/页面、上传与分片、缩略图封面(GD/ffmpeg读信息)、元数据 API、任务派发与重试 | ❌ 跑 AI 模型；❌ 响应式转码 |
| Python AI Worker（容器） | 任务认领、ffmpeg 自适应抽帧(5–10s+补帧)、InsightFace 检测/特征、聚类、结果写回 | ❌ 直接响应 HTTP；❌ 并发>1 |
| MySQL | 元数据 + tasks 表（两容器唯一契约点） | ❌ 存文件本身 |
| 数据卷 | originals / derived 分离 | — |

## 5. 主要 API 草案

| 方法/路径 | 说明 | 要点 |
|---|---|---|
| `POST /login` | 登录 | 限流 5 次/分钟 |
| `POST /api/media/init` | 创建上传会话 | 文件名/大小/sha256 → 秒传判断或 upload_id |
| `POST /api/media/chunk` | 分片上传 | ≥50MB 启用，断点续传 |
| `POST /api/media/complete` | 完成上传 | 合并分片→落盘→写 media→派发 tasks |
| `GET /api/timeline?ym=…&cursor=…` | 时间线分页 | 只返回缩略图 URL |
| `GET /api/media/{id}` | 媒体详情 | 视频含 frames[]、逐帧人物、出现人物汇总 |
| `GET /api/people` / `PATCH /api/people/{id}` | 人物列表/命名·合并 | name=NULL 为未命名 |
| `GET /api/people/{id}/media` | 某人物的媒体 | 照片 + 出现的视频 |
| `GET /api/tasks?status=…` | 任务状态 | 重试: `POST /api/tasks/{id}/retry` |
| `GET|PUT /api/settings` | 设置 | 抽帧策略(自适应5–10s)/聚类阈值/并发(锁1) |
| `GET /media-file/{id}` `GET /thumb/{id}` | 原文件/缩略图流 | nginx X-Accel 静态服务 |

认证：Session + CSRF（同域），所有 API 需登录。手机公网访问需 HTTPS + 登录限流。

## 6. 容量与性能预估（2核4G）

| 项 | 预估 |
|---|---|
| 存量回溯（~8,400 文件 / 10GB） | 无 GPU 约 1–2s/张 + 视频抽帧，总计 3–6 小时，一次性过夜任务 |
| 视频抽帧 | 自适应 5–10s/帧 + 场景变化补帧；10 分钟视频 ≈ 60–120 帧 ≈ 1–3 分钟处理（约为固定 2s/帧方案的 1/4 耗时） |
| 内存 | MySQL ~400M + PHP ~100M + Worker 峰值 ~1.5G，留有余量 |
| 浏览体验 | 时间线/网格全部走缩略图，原图/nginx 直出 |
