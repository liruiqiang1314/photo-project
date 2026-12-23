# 3D / 纹理资产来源与许可（原型评审用）

## 总原则

- 所有 GLB 模型与 PNG 纹理均为 **本项目工具本地程序化生成**，无第三方模型文件。
- 生成工具：`tools/gen-assets.mjs`（Node + vendored three.js 几何序列化 + 自写 PNG 编码器）。
- 产物许可以 **CC0 1.0（公有领域贡献）** 提供，可自由使用、修改、再分发。
- **完全离线**：页面运行不依赖任何外链模型/纹理；Three.js 与 GLTFLoader 也已本地化。

## 文件清单与大小

| 文件 | 大小 | 内容 | 许可 |
|---|---|---|---|
| `assets/3d/facade.glb` | 15.4 KB | 图书馆立面：主体/屋檐/4石柱/台阶/门框 | CC0 |
| `assets/3d/bookshelf.glb` | 9.3 KB | 书架单元：背板/侧板/3层隔板 | CC0 |
| `assets/3d/book.glb` | 3.5 KB | 立放书本：`Cover`/`Pages` 命名节点 | CC0 |
| `assets/3d/openbook.glb` | 3.5 KB | 摊开书：`BackCover`/`SpineBar` 命名节点 | CC0 |
| `assets/textures/wood.png` | 85.0 KB | 256×256 木纹（条板+纹理噪声） | CC0 |
| `assets/textures/stone.png` | 77.5 KB | 256×256 石材（低频斑块+噪声） | CC0 |
| `assets/textures/floor.png` | 73.1 KB | 256×256 拼花地板 | CC0 |

**资产总量约 267 KB**（不含引擎）。引擎文件：

| 文件 | 大小 | 来源 | 许可 |
|---|---|---|---|
| `tools/vendor/three.min.js` | 603 KB | three.js r128 官方构建（仅开发工具与页面本地引用） | MIT |
| `tools/vendor/GLTFLoader.js` | 97 KB | three.js r128 examples/js 加载器 | MIT |

## 重新生成

```bash
cd prototype && node tools/gen-assets.mjs
```

## 降级链（页面内自动执行）

```
GLB/纹理 全部本地加载成功 → 完整 PBR 场景
个别资产失败 → 该项用程序化几何/纯色替代，左上角提示缺失清单
GLTFLoader 不可用 → 纯程序化场景（等同轻量版）
WebGL 不可用 → 引导跳转 2D CSS 动线版（library-exterior.html）
```

## 未使用外部第三方模型的原因

- 公共可再分发 GLB 库（如 Khronos glTF-Sample-Assets）中的模型多为汽车/头盔等无关联题材，体积大（数百 KB~数 MB）；
- 原型所需"书架/书本/立面"自建几何 + 程序纹理已足够表达设计意图，且体积可控、许可零风险；
- 正式开发阶段若引入雕刻资产（Blender 制作或 CC0 模型库），将沿用本文件格式补充登记。
