/**
 * 全景原型图生成器（等距柱状 equirectangular 2:1）
 * 产出：assets/pano/pano-exterior.png / pano-hall.png / pano-shelf.png
 * 运行：node tools/gen-pano.mjs
 * 许可：产物由本项目自生成，CC0 1.0。真实素材就位后直接覆盖同名文件（尺寸保持 2048x1024 或更高 4096x2048）。
 */
import fs from 'fs';
import path from 'path';
import zlib from 'zlib';
import { fileURLToPath } from 'url';

const here = path.dirname(fileURLToPath(import.meta.url));
const outDir = path.resolve(here, '..', 'assets', 'pano');
fs.mkdirSync(outDir, { recursive: true });

/* ---- PNG 编码 ---- */
const CRC_T = (() => { const t = new Int32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1); t[n] = c; } return t; })();
function crc32(b) { let c = -1; for (let i = 0; i < b.length; i++) c = CRC_T[(c ^ b[i]) & 0xFF] ^ (c >>> 8); return (~c) >>> 0; }
function chunk(type, data) { const b = Buffer.alloc(8 + data.length + 4); b.writeUInt32BE(data.length, 0); b.write(type, 4, 'ascii'); data.copy(b, 8); b.writeUInt32BE(crc32(Buffer.concat([Buffer.from(type, 'ascii'), data])), 8 + data.length); return b; }
function writePNG(file, w, h, rgb) {
  const raw = Buffer.alloc((w * 3 + 1) * h);
  for (let y = 0; y < h; y++) { raw[y * (w * 3 + 1)] = 0; rgb.copy(raw, y * (w * 3 + 1) + 1, y * w * 3, (y + 1) * w * 3); }
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  fs.writeFileSync(file, Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]),
    chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw, { level: 8 })), chunk('IEND', Buffer.alloc(0)),
  ]));
  return fs.statSync(file).size;
}

const W = 2048, H = 1024;
let seed = 7;
function rnd() { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed / 0x7fffffff; }
function mix(a, b, k) { return a + (b - a) * k; }
function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
function lerpC(c1, c2, k) { return [mix(c1[0], c2[0], k), mix(c1[1], c2[1], k), mix(c1[2], c2[2], k)]; }
function gauss(d, s) { return Math.exp(-(d * d) / (2 * s * s)); }

function render(file, painter) {
  const rgb = Buffer.alloc(W * H * 3);
  // 逐行由 painter 决定颜色（可跨列）
  for (let y = 0; y < H; y++) {
    const row = rgb.subarray(y * W * 3, (y + 1) * W * 3);
    painter(y, (x, c) => {
      const i = x * 3;
      row[i] = clamp(c[0], 0, 255) | 0; row[i + 1] = clamp(c[1], 0, 255) | 0; row[i + 2] = clamp(c[2], 0, 255) | 0;
    });
  }
  return writePNG(path.join(outDir, file), W, H, rgb);
}
// 竖直线段批量绘制（柱/书脊）
function vline(painter, x, y0, y1, c) { for (let y = y0; y <= y1; y++) painter(y, (px, pc) => { if (px === x) return c; }); }
// 更直接：一次性构建后处理列函数不现实，改为先填渐变再逐列画竖条到缓冲
function renderBuf(file, draw) {
  const rgb = Buffer.alloc(W * H * 3);
  const set = (x, y, c) => { if (x < 0 || x >= W || y < 0 || y >= H) return; const i = (y * W + x) * 3; rgb[i] = clamp(c[0], 0, 255) | 0; rgb[i + 1] = clamp(c[1], 0, 255) | 0; rgb[i + 2] = clamp(c[2], 0, 255) | 0; };
  const get = (x, y) => { const i = (y * W + x) * 3; return [rgb[i], rgb[i + 1], rgb[i + 2]]; };
  draw(set, get);
  return writePNG(path.join(outDir, file), W, H, rgb);
}
function grad(set, y, x0, x1, top, bot, k) { const c = lerpC(top, bot, k); for (let x = x0; x < x1; x++) set(x, y, c); }

/* ================= 1) 外景 ================= */
const extSize = renderBuf('pano-exterior.png', (set, get) => {
  const SKY_T = [126, 176, 226], SKY_B = [214, 230, 244];
  const GND_T = [201, 186, 158], GND_B = [150, 136, 110];
  const HORIZON = 0.52;
  for (let y = 0; y < H; y++) {
    const v = y / H;
    if (v < HORIZON) grad(set, y, 0, W, SKY_T, SKY_B, v / HORIZON);
    else grad(set, y, 0, W, GND_T, GND_B, (v - HORIZON) / (1 - HORIZON));
  }
  const px = (u, v) => [Math.round(u * W) % W, Math.round(v * H)];
  // 太阳光晕（u=0.15）
  const [sx, sy] = px(0.15, 0.10);
  for (let dy = -140; dy <= 140; dy++) for (let dx = -140; dx <= 140; dx++) {
    const d = Math.hypot(dx, dy * 1.6); if (d > 140) continue;
    const [x, y] = [sx + dx, sy + dy];
    const k = gauss(d, 55); if (k < 0.04) continue;
    set(x, y, lerpC(get(x, y), [255, 244, 214], k * 0.9));
  }
  // 云
  for (let i = 0; i < 14; i++) {
    const cu = rnd(), cv = 0.06 + rnd() * 0.22, cw = 60 + rnd() * 130, ch = 8 + rnd() * 16;
    for (let dy = -ch; dy <= ch; dy++) for (let dx = -cw; dx <= cw; dx++) {
      const d = Math.hypot(dx / cw, dy / ch); if (d > 1) continue;
      const [x, y] = [(Math.round(cu * W) + dx + W) % W, Math.round(cv * H) + dy];
      set(x, y, lerpC(get(x, y), [250, 252, 254], (1 - d) * 0.85));
    }
  }
  // 建筑主体带（v 0.18–0.52），仅在中段 60% 可见（其余是天空/树）
  const bT = 0.18, bB = 0.52;
  const wallC = [232, 221, 200], wallD = [214, 200, 176];
  for (let u = 0; u < 1; u++) {
    const x = Math.round(u * W);
    // 立面横向渐变（两端稍暗）
    const edge = Math.min(u, 1 - u) * 6; const dim = clamp(edge, 0, 1) * 0.35 + 0.65;
    for (let y = Math.round(bT * H); y < Math.round(bB * H); y++) {
      const v = (y / H - bT) / (bB - bT);
      let c = lerpC(wallC.map(q => q * dim), wallD.map(q => q * dim), v);
      // 石缝横线
      if (y % 26 === 0) c = c.map(q => q * 0.92);
      set(x, y, c);
    }
  }
  // 屋檐
  for (let y = Math.round(0.16 * H); y < Math.round(0.185 * H); y++) for (let x = Math.round(0.18 * W); x < Math.round(0.82 * W); x++) set(x, y, [122, 96, 62]);
  // 石柱（等距柱状里垂直线保持垂直）
  for (const cu of [0.28, 0.38, 0.62, 0.72]) {
    for (let x = Math.round((cu - 0.012) * W); x < Math.round((cu + 0.012) * W); x++)
      for (let y = Math.round(0.22 * H); y < Math.round(0.52 * H); y++) {
        const c = [238, 230, 212].map((q, i) => q * (1 - Math.abs(x / W - cu) / 0.012 * 0.18));
        set(x, y, c);
      }
  }
  // 大门（u=0.5 中央）：双开木门 + 门缝光
  const dU0 = 0.472, dU1 = 0.528, dT = 0.26, dB = 0.52;
  for (let x = Math.round(dU0 * W); x < Math.round(dU1 * W); x++) {
    const inSeam = Math.abs(x / W - 0.5) < 0.004;
    for (let y = Math.round(dT * H); y < Math.round(dB * H); y++) {
      const v = (y / H - dT) / (dB - dT);
      if (inSeam) set(x, y, lerpC([255, 226, 160], [180, 140, 80], v));
      else {
        const c = lerpC([128, 92, 54], [88, 62, 36], v);
        set(x, y, (x % 34 === 0) ? c.map(q => q * 0.8) : c);
      }
    }
  }
  // 门框
  for (let x = Math.round((dU0 - 0.014) * W); x < Math.round(dU0 * W); x++) for (let y = Math.round(dT * H) - 8; y < Math.round(dB * H); y++) set(x, y, [70, 52, 32]);
  for (let x = Math.round(dU1 * W); x < Math.round((dU1 + 0.014) * W); x++) for (let y = Math.round(dT * H) - 8; y < Math.round(dB * H); y++) set(x, y, [70, 52, 32]);
  for (let x = Math.round(dU0 * W); x < Math.round(dU1 * W); x++) for (let y = Math.round(dT * H) - 10; y < Math.round(dT * H) - 2; y++) set(x, y, [70, 52, 32]);
  // 台阶
  for (let i = 0; i < 3; i++) {
    const y0 = Math.round((0.52 + i * 0.02) * H), y1 = Math.round((0.52 + (i + 1) * 0.02) * H);
    const c = [222 - i * 14, 210 - i * 14, 188 - i * 14];
    for (let x = Math.round((0.44 - i * 0.01) * W); x < Math.round((0.56 + i * 0.01) * W); x++) for (let y = y0; y < y1; y++) set(x, y, c);
  }
  // 两侧树丛（暗绿椭圆簇）
  for (const tu of [0.06, 0.13, 0.87, 0.94]) {
    for (let i = 0; i < 26; i++) {
      const cu = tu + (rnd() - 0.5) * 0.05, cv = 0.34 + rnd() * 0.13, r = 14 + rnd() * 30;
      for (let dy = -r; dy <= r; dy++) for (let dx = -r; dx <= r; dx++) {
        const d = Math.hypot(dx, dy); if (d > r) continue;
        const [x, y] = [(Math.round(cu * W) + dx + W) % W, Math.round(cv * H) + dy];
        set(x, y, lerpC(get(x, y), [58 + rnd() * 30, 92 + rnd() * 30, 48 + rnd() * 20], 0.75));
      }
    }
  }
  // 招牌
  for (let x = Math.round(0.435 * W); x < Math.round(0.565 * W); x++) for (let y = Math.round(0.205 * H); y < Math.round(0.235 * H); y++) {
    const edge = (x === Math.round(0.435 * W) || x === Math.round(0.565 * W) - 1 || y === Math.round(0.205 * H) || y === Math.round(0.235 * H) - 1);
    set(x, y, edge ? [92, 70, 44] : [111, 86, 54]);
  }
  // 招牌文字（简单亮块笔划）
  for (let i = 0; i < 5; i++) {
    const tx = Math.round((0.452 + i * 0.02) * W);
    for (let x = tx; x < tx + 10; x++) for (let y = Math.round(0.213 * H); y < Math.round(0.227 * H); y++) set(x, y, [245, 236, 216]);
  }
});

/* ================= 2) 大厅 ================= */
const hallSize = renderBuf('pano-hall.png', (set, get) => {
  const CEIL_T = [38, 30, 22], CEIL_B = [64, 52, 38];
  const WALL_T = [96, 78, 56], WALL_B = [120, 98, 70];
  const FLOOR_T = [148, 122, 88], FLOOR_B = [92, 74, 52];
  const CE = 0.30, WA = 0.30, WB = 0.44, FL = 0.72;
  for (let y = 0; y < H; y++) {
    const v = y / H;
    if (v < CE) grad(set, y, 0, W, CEIL_T, CEIL_B, v / CE);
    else if (v < WB) grad(set, y, 0, W, WALL_T, WALL_B, (v - WA) / (WB - WA));
    else if (v < FL) grad(set, y, 0, W, [70, 50, 30], [52, 36, 22], (v - WB) / (FL - WB));
    else grad(set, y, 0, W, FLOOR_T, FLOOR_B, (v - FL) / (1 - FL));
  }
  // 书架带：把 v 0.44–0.72 的墙面变成书架（三层隔板+书脊）
  const cols = ['#b0485a','#c8874e','#4aa8d8','#8a6fc8','#58b98a','#d8a84e','#c85f8a','#5a8ac8','#d87f4e','#6ac8b8'];
  const shelfTop = 0.44, shelfBot = 0.72;
  for (let u = 0; u < 1; u++) {
    const x = Math.round(u * W);
    const shelfIdx = Math.floor(u * 14);               // 14 个书架单元
    const inGap = (u * 14) % 1 < 0.06;                 // 单元间空隙
    for (let y = Math.round(shelfTop * H); y < Math.round(shelfBot * H); y++) {
      const v = (y / H - shelfTop) / (shelfBot - shelfTop);
      const layer = v * 3;
      const inBoard = (layer % 1) > 0.86;              // 隔板
      if (inGap) { set(x, y, lerpC([64, 46, 28], [46, 32, 20], v)); continue; }
      if (inBoard) { set(x, y, lerpC([92, 66, 40], [70, 50, 30], v)); continue; }
      // 书脊：按单元+列伪随机颜色与高度
      const sp = (u * 14) % 1;
      const bIdx = Math.floor(sp * 16) + shelfIdx * 3;
      const c = cols[bIdx % cols.length];
      const rgbC = [parseInt(c.slice(1, 3), 16), parseInt(c.slice(3, 5), 16), parseInt(c.slice(5, 7), 16)];
      const hh = 0.55 + ((bIdx * 37) % 40) / 100;       // 书高
      const inBook = (1 - v) < hh && (sp * 16) % 1 > 0.08;
      if (inBook) {
        const shade = 0.8 + ((bIdx * 17) % 30) / 100;
        set(x, y, rgbC.map(q => q * shade * (0.5 + v * 0.7)));
      } else set(x, y, lerpC([80, 58, 36], [60, 42, 26], v)); // 架内阴影
    }
  }
  // 三盏吊灯光晕（u 0.25/0.5/0.75, v≈0.16）
  for (const lu of [0.25, 0.5, 0.75]) {
    const [lx, ly] = [Math.round(lu * W), Math.round(0.16 * H)];
    for (let dy = -150; dy <= 150; dy++) for (let dx = -150; dx <= 150; dx++) {
      const d = Math.hypot(dx, dy * 1.3); if (d > 150) continue;
      const [x, y] = [(lx + dx + W) % W, ly + dy];
      const k = gauss(d, 60);
      set(x, y, lerpC(get(x, y), [255, 226, 168], k * 0.75));
      // 灯罩剪影
      if (Math.abs(dx) < 26 && dy > -6 && dy < 8) set(x, y, [50, 36, 22]);
    }
  }
  // 地板拼花竖缝（放射感：缝向上收拢）
  for (let y = Math.round(FL * H); y < H; y++) {
    const v = (y / H - FL) / (1 - FL);
    for (let s = 0; s < 16; s++) {
      const su = s / 16;
      const wob = (su - 0.5) * (1 - v) * 0.22;   // 越远越靠中
      const x = Math.round(((su + wob) % 1) * W);
      set(x, y, [92 - 20 * (1 - v), 74 - 16 * (1 - v), 52 - 12 * (1 - v)]);
    }
  }
  // 中央地毯
  for (let y = Math.round(0.78 * H); y < H; y++) {
    const v = (y - 0.78 * H) / (H - 0.78 * H);
    const halfW = (0.10 + v * 0.16) * W;
    for (let x = Math.round(0.5 * W - halfW); x < Math.round(0.5 * W + halfW); x++) {
      const c = lerpC([142, 62, 54], [96, 40, 36], v);
      set(x, y, (Math.round((x - 0.5 * W + halfW) / 26) % 5 === 0) ? c.map(q => q * 0.85) : c);
    }
  }
  // 出口大门（u=0.5, 在书架带挖一个门洞形亮块）
  for (let x = Math.round(0.482 * W); x < Math.round(0.518 * W); x++)
    for (let y = Math.round(0.46 * H); y < Math.round(0.70 * H); y++) {
      const v = (y - 0.46 * H) / (0.24 * H);
      set(x, y, lerpC([255, 232, 180], [180, 150, 104], v));
    }
});

/* ================= 3) 书架近景 ================= */
const shelfSize = renderBuf('pano-shelf.png', (set, get) => {
  const BG_T = [58, 42, 26], BG_B = [34, 24, 15];
  for (let y = 0; y < H; y++) grad(set, y, 0, W, BG_T, BG_B, y / H);
  const cols = ['#b0485a','#c8874e','#4aa8d8','#8a6fc8','#58b98a','#d8a84e','#c85f8a','#5a8ac8','#d87f4e','#6ac8b8','#9a5ab0','#c8b04e'];
  // 三层大书架占 v 0.10–0.80，u 0.10–0.90
  const u0 = 0.10, u1 = 0.90, v0 = 0.10, v1 = 0.80, layers = 3;
  for (let u = u0; u < u1; u += 1 / W) {
    const x = Math.round(u * W);
    const inFrame = (u < u0 + 0.012) || (u > u1 - 0.012);
    for (let y = Math.round(v0 * H); y < Math.round(v1 * H); y++) {
      const v = clamp((y / H - v0) / (v1 - v0), 0, 1);
      const layer = v * layers;
      const li = Math.max(0, Math.min(layers - 1, Math.floor(layer)));
      const lv = layer % 1;
      if (inFrame || (u - u0) % 0.2 < 0.008) { set(x, y, lerpC([74, 52, 30], [56, 38, 22], v)); continue; } // 框+立柱
      if (lv > 0.90) { set(x, y, lerpC([96, 68, 40], [72, 50, 30], v)); continue; }                        // 隔板
      // 书脊
      const lane = Math.floor((u - u0) / 0.2);            // 4 跨
      const sp = ((u - u0) / 0.2) % 1;
      const bIdx = Math.floor(sp * 30) + li * 7 + lane * 3;
      const c = cols[bIdx % cols.length];
      const rgbC = [parseInt(c.slice(1, 3), 16), parseInt(c.slice(3, 5), 16), parseInt(c.slice(5, 7), 16)];
      const hh = 0.5 + ((bIdx * 41) % 46) / 100;
      const inBook = (1 - lv) < hh * 0.9 && (sp * 30) % 1 > 0.06;
      if (inBook) {
        const shade = 0.75 + ((bIdx * 13) % 35) / 100;
        let cc = rgbC.map(q => q * shade * (0.65 + v * 0.5));
        if ((sp * 30) % 1 < 0.10) cc = cc.map(q => q * 0.7);   // 书脊阴影缝
        set(x, y, cc);
      } else set(x, y, lerpC([70, 50, 30], [50, 34, 20], v));
    }
  }
  // 顶部暖光带（吊灯近照）
  for (const lu of [0.3, 0.7]) {
    const [lx, ly] = [Math.round(lu * W), Math.round(0.06 * H)];
    for (let dy = -110; dy <= 110; dy++) for (let dx = -110; dx <= 110; dx++) {
      const d = Math.hypot(dx, dy * 1.2); if (d > 110) continue;
      const [x, y] = [(lx + dx + W) % W, ly + dy];
      const k = gauss(d, 45);
      set(x, y, lerpC(get(x, y), [255, 224, 160], k * 0.8));
    }
  }
  // 底部桌面木纹（低噪声，利于压缩）
  for (let y = Math.round(0.82 * H); y < H; y++) {
    const v = (y - 0.82 * H) / (0.18 * H);
    for (let x = 0; x < W; x++) {
      const g = Math.sin(x * 0.045 + Math.sin(y * 0.09) * 2.4) * 9;
      const c = [188 + g, 138 + g, 92 + g].map(q => q * (0.75 + v * 0.3));
      set(x, y, c);
    }
  }
});

console.log(`${(extSize / 1024).toFixed(0)} KB\tassets/pano/pano-exterior.png`);
console.log(`${(hallSize / 1024).toFixed(0)} KB\tassets/pano/pano-hall.png`);
console.log(`${(shelfSize / 1024).toFixed(0)} KB\tassets/pano/pano-shelf.png`);
console.log('完成（CC0 占位全景，可整体替换真实素材）。');
