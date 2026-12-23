/**
 * photo-project 原型资产生成器
 * 产出：assets/3d/*.glb（自建几何体）、assets/textures/*.png（程序化纹理）
 * 运行：node tools/gen-assets.mjs
 * 依赖：tools/vendor/three.min.js（MIT, three.js r128）
 * 许可：本脚本产物（GLB/PNG）由本项目自生成，按 CC0 1.0 提供，可自由再分发。
 */
import fs from 'fs';
import path from 'path';
import zlib from 'zlib';
import { fileURLToPath } from 'url';
import { createRequire } from 'module';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const require = createRequire(import.meta.url);
const THREE = require('./vendor/three.min.js');

const A3D = path.join(root, 'assets', '3d');
const ATEX = path.join(root, 'assets', 'textures');
fs.mkdirSync(A3D, { recursive: true });
fs.mkdirSync(ATEX, { recursive: true });

/* ---------------- GLB 写出 ---------------- */
function box(w, h, d, x, y, z, matIdx, out) {
  const g = new THREE.BoxGeometry(w, h, d);
  g.translate(x, y, z);
  out.push({
    mat: matIdx,
    pos: g.attributes.position.array,
    nrm: g.attributes.normal.array,
    uv: g.attributes.uv.array,
    idx: g.index.array,
  });
}
function writeGLB(file, prims, materials) {
  const binParts = [];
  let binLen = 0;
  const bufferViews = [], accessors = [], meshes = { primitives: [] };
  function addView(typedArr, target) {
    const bytes = Buffer.from(typedArr.buffer, typedArr.byteOffset, typedArr.byteLength);
    const pad = (4 - (binLen % 4)) % 4;
    if (pad) { binParts.push(Buffer.alloc(pad)); binLen += pad; }
    bufferViews.push({ buffer: 0, byteOffset: binLen, byteLength: bytes.length });
    binParts.push(bytes); binLen += bytes.length;
    return bufferViews.length - 1;
  }
  for (const p of prims) {
    const pv = addView(p.pos), nv = addView(p.nrm), uvv = addView(p.uv), iv = addView(p.idx);
    const mn = [Infinity, Infinity, Infinity], mx = [-Infinity, -Infinity, -Infinity];
    for (let i = 0; i < p.pos.length; i += 3)
      for (let k = 0; k < 3; k++) { mn[k] = Math.min(mn[k], p.pos[i + k]); mx[k] = Math.max(mx[k], p.pos[i + k]); }
    accessors.push({ bufferView: pv, componentType: 5126, count: p.pos.length / 3, type: 'VEC3', min: mn, max: mx });
    accessors.push({ bufferView: nv, componentType: 5126, count: p.nrm.length / 3, type: 'VEC3' });
    accessors.push({ bufferView: uvv, componentType: 5126, count: p.uv.length / 2, type: 'VEC2' });
    accessors.push({ bufferView: iv, componentType: 5123, count: p.idx.length, type: 'SCALAR' });
    meshes.primitives.push({
      attributes: { POSITION: accessors.length - 4, NORMAL: accessors.length - 3, TEXCOORD_0: accessors.length - 2 },
      indices: accessors.length - 1, material: p.mat,
    });
  }
  const nodes = (materials.nodes || []).map((n, i) => ({ mesh: i, name: n }));
  const gltf = {
    asset: { version: '2.0', generator: 'photo-project prototype asset tool' },
    scene: 0, scenes: [{ nodes: nodes.map((_, i) => i) }],
    nodes: nodes.length ? nodes : [{ mesh: 0, name: 'root' }],
    meshes: nodes.length ? nodes.map((_, i) => ({ primitives: [meshes.primitives[i]] })) : [meshes],
    materials: materials.list.map(m => ({
      name: m.name,
      pbrMetallicRoughness: { baseColorFactor: m.color, metallicFactor: m.metallic ?? 0.05, roughnessFactor: m.roughness ?? 0.8 },
    })),
    accessors, bufferViews, buffers: [{ byteLength: binLen }],
  };
  if (nodes.length) {
    // 每个节点一个 mesh（primitive 一一对应）
  } else {
    gltf.nodes = [{ mesh: 0, name: 'root' }];
    gltf.meshes = [meshes];
  }
  const jsonBuf = Buffer.from(JSON.stringify(gltf), 'utf8');
  const jsonPad = (4 - (jsonBuf.length % 4)) % 4;
  const jsonChunk = Buffer.concat([jsonBuf, Buffer.alloc(jsonPad, 0x20)]);
  const binBuf = Buffer.concat(binParts);
  const binPad = (4 - (binBuf.length % 4)) % 4;
  const binChunk = Buffer.concat([binBuf, Buffer.alloc(binPad, 0x00)]);
  const header = Buffer.alloc(12);
  header.writeUInt32LE(0x46546C67, 0); header.writeUInt32LE(2, 4);
  header.writeUInt32LE(12 + 8 + jsonChunk.length + 8 + binChunk.length, 8);
  const c1 = Buffer.alloc(8); c1.writeUInt32LE(jsonChunk.length, 0); c1.write('JSON', 4, 'ascii');
  const c2 = Buffer.alloc(8); c2.writeUInt32LE(binChunk.length, 0); c2.write('BIN\0', 4, 'ascii');
  fs.writeFileSync(file, Buffer.concat([header, c1, jsonChunk, c2, binChunk]));
  return fs.statSync(file).size;
}

/* ---------------- PNG 写出 ---------------- */
const CRC_T = (() => {
  const t = new Int32Array(256);
  for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1); t[n] = c; }
  return t;
})();
function crc32(buf) { let c = -1; for (let i = 0; i < buf.length; i++) c = CRC_T[(c ^ buf[i]) & 0xFF] ^ (c >>> 8); return (~c) >>> 0; }
function writePNG(file, w, h, rgb) {
  const raw = Buffer.alloc((w * 3 + 1) * h);
  for (let y = 0; y < h; y++) { raw[y * (w * 3 + 1)] = 0; rgb.copy(raw, y * (w * 3 + 1) + 1, y * w * 3, (y + 1) * w * 3); }
  const idat = zlib.deflateSync(raw, { level: 9 });
  function chunk(type, data) {
    const b = Buffer.alloc(8 + data.length + 4);
    b.writeUInt32BE(data.length, 0); b.write(type, 4, 'ascii'); data.copy(b, 8);
    b.writeUInt32BE(crc32(Buffer.concat([Buffer.from(type, 'ascii'), data])), 8 + data.length);
    return b;
  }
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4);
  ihdr[8] = 8; ihdr[9] = 2; ihdr[10] = 0; ihdr[11] = 0; ihdr[12] = 0;
  const out = Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]),
    chunk('IHDR', ihdr), chunk('IDAT', idat), chunk('IEND', Buffer.alloc(0)),
  ]);
  fs.writeFileSync(file, out);
  return out.length;
}
let seed = 42;
function rnd() { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed / 0x7fffffff; }

/* ---------------- 纹理 ---------------- */
const S = 256;
function genWood() {
  const rgb = Buffer.alloc(S * S * 3);
  const plankH = 32;
  for (let y = 0; y < S; y++) {
    const plank = Math.floor(y / plankH);
    const base = 128 + ((plank * 53) % 40) - 20;
    for (let x = 0; x < S; x++) {
      const grain = Math.sin(x * 0.09 + plank * 7 + Math.sin(y * 0.35 + plank) * 2.2) * 14;
      const n = (rnd() - 0.5) * 16;
      const v = Math.max(0, Math.min(255, base + grain + n));
      const i = (y * S + x) * 3;
      rgb[i] = v * 1.28; rgb[i + 1] = v * 0.86; rgb[i + 2] = v * 0.58;
      if (y % plankH === 0 || y % plankH === plankH - 1) { rgb[i] *= 0.72; rgb[i + 1] *= 0.72; rgb[i + 2] *= 0.72; }
    }
  }
  return writePNG(path.join(ATEX, 'wood.png'), S, S, rgb);
}
function genStone() {
  const rgb = Buffer.alloc(S * S * 3);
  for (let y = 0; y < S; y++) for (let x = 0; x < S; x++) {
    const blot = Math.sin(x * 0.05 + Math.sin(y * 0.08) * 3) * Math.sin(y * 0.04 + x * 0.02) * 18;
    const n = (rnd() - 0.5) * 20;
    const v = Math.max(0, Math.min(255, 205 + blot + n));
    const i = (y * S + x) * 3;
    rgb[i] = v * 0.97; rgb[i + 1] = v * 0.92; rgb[i + 2] = v * 0.82;
  }
  return writePNG(path.join(ATEX, 'stone.png'), S, S, rgb);
}
function genFloor() {
  const rgb = Buffer.alloc(S * S * 3);
  const cell = 64;
  for (let y = 0; y < S; y++) for (let x = 0; x < S; x++) {
    const cx = Math.floor(x / cell), cy = Math.floor(y / cell);
    const horiz = (cx + cy) % 2 === 0;
    const gx = horiz ? x % cell : y % cell, gy = horiz ? y % cell : x % cell;
    const grain = Math.sin(gx * 0.22 + cy * 9 + Math.sin(gy * 0.1) * 2) * 12;
    const n = (rnd() - 0.5) * 12;
    const v = Math.max(0, Math.min(255, 150 + grain + n));
    const i = (y * S + x) * 3;
    rgb[i] = v * 1.22; rgb[i + 1] = v * 0.88; rgb[i + 2] = v * 0.6;
    if (gx === 0 || gy === 0) { rgb[i] *= 0.75; rgb[i + 1] *= 0.75; rgb[i + 2] *= 0.75; }
  }
  return writePNG(path.join(ATEX, 'floor.png'), S, S, rgb);
}

/* ---------------- 模型 ---------------- */
function genFacade() {
  const p = []; const mats = { list: [
    { name: 'wall',   color: [0.91, 0.87, 0.78, 1] },
    { name: 'roof',   color: [0.54, 0.43, 0.27, 1] },
    { name: 'column', color: [0.94, 0.90, 0.82, 1] },
    { name: 'step',   color: [0.90, 0.86, 0.78, 1] },
    { name: 'jamb',   color: [0.42, 0.31, 0.18, 1] },
  ]};
  box(12, 7, 6, 0, 3.5, -1, 0, p);            // 主体
  box(13.4, 0.7, 7, 0, 7.35, -1, 1, p);       // 屋檐
  for (const x of [-5, -3.2, 3.2, 5]) box(0.55, 5.2, 0.55, x, 2.6, 2.3, 2, p); // 石柱
  box(4.2, 0.3, 1.6, 0, 0.15, 3.1, 3, p);     // 台阶
  box(0.18, 3.7, 0.3, -1.45, 1.85, 2.42, 4, p); // 门框左
  box(0.18, 3.7, 0.3, 1.45, 1.85, 2.42, 4, p);  // 门框右
  box(3.1, 0.2, 0.3, 0, 3.75, 2.42, 4, p);      // 门楣
  return writeGLB(path.join(A3D, 'facade.glb'), p, mats);
}
function genShelf() {
  const p = []; const mats = { list: [
    { name: 'frame',  color: [0.42, 0.30, 0.18, 1] },
    { name: 'board',  color: [0.36, 0.26, 0.15, 1] },
  ]};
  box(3.2, 3.3, 0.28, 0, 1.65, -0.1, 0, p);
  box(0.06, 3.3, 0.62, -1.57, 1.65, 0.1, 0, p);
  box(0.06, 3.3, 0.62, 1.57, 1.65, 0.1, 0, p);
  for (const y of [0.35, 1.55, 2.75]) box(3.2, 0.1, 0.62, 0, y, 0.1, 1, p);
  return writeGLB(path.join(A3D, 'bookshelf.glb'), p, mats);
}
function genBook() {
  const p = []; const mats = { list: [
    { name: 'Cover', color: [0.62, 0.25, 0.3, 1] },
    { name: 'Pages', color: [0.96, 0.94, 0.86, 1] },
  ]};
  box(0.24, 0.98, 0.52, 0, 0, 0, 0, p);      // Cover
  box(0.2, 0.9, 0.46, 0, -0.01, 0.045, 1, p); // Pages（略前伸露出书口）
  return writeGLB(path.join(A3D, 'book.glb'), p, { ...mats, nodes: ['Cover', 'Pages'] });
}
function genOpenBook() {
  const p = []; const mats = { list: [
    { name: 'BackCover', color: [0.36, 0.14, 0.2, 1] },
    { name: 'SpineBar',  color: [0.30, 0.11, 0.17, 1] },
  ]};
  box(2.16, 0.05, 1.56, 0, 0.026, 0, 0, p);  // 封底（摊开）
  box(0.14, 0.06, 1.56, 0, 0.03, 0, 1, p);   // 书脊条
  return writeGLB(path.join(A3D, 'openbook.glb'), p, { ...mats, nodes: ['BackCover', 'SpineBar'] });
}

const sizes = {
  'assets/textures/wood.png': genWood(),
  'assets/textures/stone.png': genStone(),
  'assets/textures/floor.png': genFloor(),
  'assets/3d/facade.glb': genFacade(),
  'assets/3d/bookshelf.glb': genShelf(),
  'assets/3d/book.glb': genBook(),
  'assets/3d/openbook.glb': genOpenBook(),
};
for (const [f, s] of Object.entries(sizes)) console.log(`${(s / 1024).toFixed(1)} KB\t${f}`);
console.log('完成。全部资产为本地自生成（CC0）。');
