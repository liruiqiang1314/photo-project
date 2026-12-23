# VR 全景素材来源与授权（proto-assets/pano/ 及 prototype/assets/pano/）

所有素材均为 **Poly Haven**（polyhaven.com）发布的真实实拍 HDRI 的 tonemapped 版本，
许可证 **CC0 1.0（公有领域贡献）**，可自由使用、修改、再分发，无需署名（本项目仍主动署名）。
来源页面统一为 `https://polyhaven.com/a/<id>`，下载于 **2025-12-23**。

原始 8192×4096 tonemapped JPG 经 LANCZOS 缩放为 **2048×1024（2:1 等距柱状 equirectangular）**、
JPEG 质量 82，用于 three.js 全景球体内侧贴图。

| 本地路径（后端） | 本地路径（原型） | 素材 ID | 名称 | 作者 | 许可证 | 来源 URL | 体积 | 下载日期 |
|---|---|---|---|---|---|---|---|---|
| `backend/public/proto-assets/pano/pano-exterior.jpg` | `prototype/assets/pano/pano-exterior.jpg` | `museumplein` | Museumplein（博物馆广场，蓝天/草地/建筑外景） | Greg Zaal | CC0 1.0 | https://dl.polyhaven.org/file/ph-assets/HDRIs/extra/Tonemapped%20JPG/museumplein.jpg | 319 KB | 2025-12-23 |
| `backend/public/proto-assets/pano/pano-hall.jpg` | `prototype/assets/pano/pano-hall.jpg` | `warm_reception_dinner` | Warm Reception Dinner（暖色吊灯/壁炉/木门大厅） | Dimitrios Savva（摄影）、Jarod Guest（处理） | CC0 1.0 | https://dl.polyhaven.org/file/ph-assets/HDRIs/extra/Tonemapped%20JPG/warm_reception_dinner.jpg | 197 KB | 2025-12-23 |
| `backend/public/proto-assets/pano/pano-shelf.jpg` | `prototype/assets/pano/pano-shelf.jpg` | `reading_room` | Reading Room（阅读室：扶手椅/书柜/木门/采光窗） | Greg Zaal | CC0 1.0 | https://dl.polyhaven.org/file/ph-assets/HDRIs/extra/Tonemapped%20JPG/reading_room.jpg | 315 KB | 2025-12-23 |

## 许可证链接

- Poly Haven 许可说明：https://polyhaven.com/license （所有资产 CC0，等同于
  Creative Commons CC0 1.0：https://creativecommons.org/publicdomain/zero/1.0/ ）
- 原始 HDRI（.hdr，用于光照烘焙）亦为同 ID 同许可，本处使用其官方 tonemapped JPG 派生。

## 场景对应与热点对齐

进入场景时初始朝向 `yaw0 = -2π × 图内经度`（对准主体）；
热点坐标 `u = (0.5 − 图内经度) mod 1`，`v = 图内纵向占比（自顶部）`。

| 场景 | 素材 | 初始视野主体（图内经度） | 热点 |
|---|---|---|---|
| exterior | museumplein | 红白色馆舍入口 (0.10) | 🚪 u .40 v .52 → hall |
| hall | warm_reception_dinner | 谷仓双开木门 (0.42) | ↩ 出口 u .08 v .55；📅 u .37 v .55；📍 u .65 v .55；👥 u .85 v .52 |
| shelf | reading_room | 左侧小书柜 (0.17) | 📖 u .33 v .55；📖 u .66 v .48；📖 u .82 v .50；↩ 回大厅 u .28 v .52 |

## 历史

本目录原先存放 `tools/gen-pano.mjs` 生成的程序化占位全景（CC0，2048×1024 PNG），
已于 2025-12-23 全部替换为上表真实实拍全景（PNG 已删除，文件名由 .png 改为 .jpg）。
