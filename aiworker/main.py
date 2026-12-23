#!/usr/bin/env python3
"""
photo-project AI/媒体 Worker（单实例串行处理，database 队列：ai_tasks 表）

职责：
- 图片：EXIF 拍摄时间/可选 GPS、缩略图（Pillow）、人脸检测+特征+聚类（InsightFace buffalo_l CPU）
- 视频：FFprobe 元数据与时长、封面帧、5–10 秒自适应抽帧（场景变化补帧）、逐帧人脸识别并全部关联到视频

约束：
- 串行处理（同一时刻 1 个任务），失败可重试（最多 3 次），失败不影响上传与浏览
- 完全本地模型，不调用任何第三方云端人脸 API
"""
import os
import re
import time
import json
import struct
import subprocess
import traceback
from datetime import datetime

import numpy as np
import pymysql
from PIL import Image

# ---------------- 配置 ----------------
DB_CONF = dict(
    host=os.environ.get('DB_HOST', 'mysql'),
    port=int(os.environ.get('DB_PORT', '3306')),
    user=os.environ.get('DB_USERNAME', 'photo'),
    password=os.environ.get('DB_PASSWORD', 'photo_pw'),
    database=os.environ.get('DB_DATABASE', 'photo_project'),
    charset='utf8mb4', autocommit=True,
)
MEDIA_ROOT = os.environ.get('MEDIA_ROOT', '/data/media')
FACE_THRESHOLD = float(os.environ.get('FACE_THRESHOLD', '0.68'))
FRAME_INTERVAL = float(os.environ.get('FRAME_INTERVAL', '8'))
MAX_FRAMES = int(os.environ.get('MAX_FRAMES', '120'))
POLL_INTERVAL = float(os.environ.get('POLL_INTERVAL', '2'))
MAX_ATTEMPTS = 3

ORIG_DIR = os.path.join(MEDIA_ROOT, 'originals')
DERIVED_DIR = os.path.join(MEDIA_ROOT, 'derived')
FACE_MODEL = None  # 延迟加载


def log(*a):
    print(f"[{datetime.now().strftime('%H:%M:%S')}]", *a, flush=True)


def db():
    return pymysql.connect(**DB_CONF)


# ---------------- 队列认领（原子） ----------------
def claim_task(conn):
    with conn.cursor(pymysql.cursors.DictCursor) as cur:
        cur.execute("""
            UPDATE ai_tasks SET status='running', claimed_at=NOW(), attempts=attempts+1
            WHERE status='pending' ORDER BY id LIMIT 1
        """)
        if not cur.rowcount:
            return None
        cur.execute("""
            SELECT t.id AS task_id, t.attempts, t.kind, m.id AS media_id, m.type, m.name,
                   m.original_path, m.sha256, m.mime, m.status AS media_status
            FROM ai_tasks t JOIN media m ON m.id = t.media_id
            WHERE t.status='running' ORDER BY t.claimed_at DESC LIMIT 1
        """)
        row = cur.fetchone()
        if row:
            log(f'claim: 任务#{row["task_id"]} media={row["media_id"]} {row["type"]}')
        return row


def finish_task(conn, task_id, media_id, status, error=None):
    with conn.cursor() as cur:
        cur.execute("UPDATE ai_tasks SET status=%s, last_error=%s WHERE id=%s", (status, error, task_id))
        if status == 'done':
            cur.execute("UPDATE media SET status='done', processed_at=NOW() WHERE id=%s", (media_id,))
        elif status == 'failed':
            cur.execute("UPDATE media SET status='failed' WHERE id=%s AND status='processing'", (media_id,))


def retry_task(conn, task_id, media_id, error):
    with conn.cursor() as cur:
        cur.execute("UPDATE ai_tasks SET status='pending', last_error=%s WHERE id=%s AND attempts < %s",
                    (error[:500], task_id, MAX_ATTEMPTS))
        ok = cur.rowcount == 1
        if not ok:
            cur.execute("UPDATE ai_tasks SET status='failed', last_error=%s WHERE id=%s", (error[:500], task_id))
            cur.execute("UPDATE media SET status='failed' WHERE id=%s AND status='processing'", (media_id,))
    return ok


def set_media_status(conn, media_id, status):
    with conn.cursor() as cur:
        cur.execute("UPDATE media SET status=%s WHERE id=%s", (status, media_id))


# ---------------- 路径工具 ----------------
def date_dir(d=None):
    d = d or datetime.now()
    return f"{d.year:04d}/{d.month:02d}"


def ensure_parent(p):
    os.makedirs(os.path.dirname(p), exist_ok=True)


# ---------------- EXIF ----------------
def parse_exif_datetime(s):
    if not s:
        return None
    try:
        return datetime.strptime(str(s).strip(), '%Y:%m:%d %H:%M:%S')
    except ValueError:
        return None


def dms_to_deg(dms, ref):
    try:
        d = float(dms[0]); m = float(dms[1]); s = float(dms[2])
    except Exception:
        return None
    deg = d + m / 60.0 + s / 3600.0
    if ref in ('S', 'W'):
        deg = -deg
    return round(deg, 6)


def extract_exif(img):
    """返回 (taken_at: datetime|None, gps: (lat,lng)|None)"""
    taken_at, gps = None, None
    try:
        ex = img.getexif()
        dt = ex.get(36867) or ex.get(306)
        taken_at = parse_exif_datetime(dt)
        gps_ifd = ex.get_ifd(34853)
        if gps_ifd:
            lat = gps_ifd.get(2); lat_ref = gps_ifd.get(1)
            lon = gps_ifd.get(4); lon_ref = gps_ifd.get(3)
            if lat and lon:
                la, lo = dms_to_deg(lat, lat_ref), dms_to_deg(lon, lon_ref)
                if la is not None and lo is not None:
                    gps = (la, lo)
    except Exception as e:
        log('exif warn:', e)
    return taken_at, gps


# ---------------- 缩略图 ----------------
def make_thumb(img, media, derived_rel_prefix):
    thumb_rel = f"thumbs/{date_dir()}/{media['sha256'][:2]}/{media['sha256']}.jpg"
    thumb_abs = os.path.join(DERIVED_DIR, thumb_rel)
    ensure_parent(thumb_abs)
    im = img.convert('RGB')
    im.thumbnail((800, 800), Image.LANCZOS)
    im.save(thumb_abs, 'JPEG', quality=82)
    return thumb_rel


# ---------------- 人脸聚类 ----------------
def get_face_model():
    global FACE_MODEL
    if FACE_MODEL is None:
        from insightface.app import FaceAnalysis
        log('加载 InsightFace buffalo_l（CPU）…')
        FACE_MODEL = FaceAnalysis(name='buffalo_l', providers=['CPUExecutionProvider'])
        FACE_MODEL.prepare(ctx_id=-1, det_size=(640, 640))
    return FACE_MODEL


def match_person(conn, vec):
    """与已有人脸比较余弦相似度，返回 (person_id, similarity) 或 (None, best)"""
    with conn.cursor(pymysql.cursors.DictCursor) as cur:
        cur.execute("SELECT person_id, vec FROM faces WHERE person_id IS NOT NULL ORDER BY id DESC LIMIT 800")
        best_sim, best_pid = -1.0, None
        for row in cur.fetchall():
            v = np.frombuffer(row['vec'], dtype=np.float32)
            denom = (np.linalg.norm(vec) * np.linalg.norm(v) + 1e-6)
            sim = float(np.dot(vec, v) / denom)
            if sim > best_sim:
                best_sim, best_pid = sim, row['person_id']
    if best_pid is not None and best_sim >= FACE_THRESHOLD:
        return best_pid, best_sim
    return None, best_sim


def save_face(conn, media, img, det, person_id, frame_id=None):
    """插入 faces 行 + 人脸裁剪小图，返回 face_id"""
    vec = np.asarray(det.normed_embedding, dtype=np.float32)
    bbox = [float(x) for x in det.bbox[:4]]
    with conn.cursor() as cur:
        cur.execute(
            "INSERT INTO faces (media_id, frame_id, person_id, vec, box, created_at) VALUES (%s,%s,%s,%s,%s,NOW())",
            (media['media_id'], frame_id, person_id, vec.tobytes(),
             json.dumps([round(bbox[0]), round(bbox[1]), round(bbox[2]), round(bbox[3])]))
        )
        face_id = cur.lastrowid
    # 裁剪人脸小图（25% 边距）
    try:
        H, W = img.shape[:2]
        x1, y1, x2, y2 = int(bbox[0]), int(bbox[1]), int(bbox[2]), int(bbox[3])
        mx, my = int((x2 - x1) * 0.25), int((y2 - y1) * 0.25)
        crop = img[max(0, y1 - my):min(H, y2 + my), max(0, x1 - mx):min(W, x2 + mx)]
        if crop.size:
            rel = f"faces/{date_dir()}/{face_id}.jpg"
            abs_p = os.path.join(DERIVED_DIR, rel)
            ensure_parent(abs_p)
            cv2_img = crop
            Image.fromarray(cv2_img[:, :, ::-1]).save(abs_p, 'JPEG', quality=85)
            with conn.cursor() as cur:
                cur.execute("UPDATE faces SET thumb_path=%s WHERE id=%s", ('derived/' + rel, face_id))
    except Exception as e:
        log('face crop warn:', e)
    return face_id


def link_media_person(conn, media_id, person_id, face_id, frame_id=None):
    with conn.cursor() as cur:
        cur.execute("""INSERT IGNORE INTO media_faces (media_id, person_id, face_id, frame_id, created_at)
                       VALUES (%s,%s,%s,%s,NOW())""", (media_id, person_id, face_id, frame_id))


# ---------------- 图片处理 ----------------
def process_photo(conn, m):
    abs_path = os.path.join(MEDIA_ROOT, m['original_path'])
    img = Image.open(abs_path)
    img.load()
    taken_at, gps = extract_exif(img)
    W, H = img.size
    thumb_rel = make_thumb(img, m, m['sha256'])
    with conn.cursor() as cur:
        cur.execute("UPDATE media SET taken_at=COALESCE(taken_at,%s), gps_lat=%s, gps_lng=%s, width=%s, height=%s, thumb_path=%s WHERE id=%s",
                    (taken_at, gps[0] if gps else None, gps[1] if gps else None, W, H, 'derived/' + thumb_rel, m['media_id']))
    img.close()

    # 人脸（cv2 BGR）
    import cv2
    cv_img = cv2.imread(abs_path)
    if cv_img is None:
        return
    scale = min(1.0, 1600 / max(cv_img.shape[:2]))
    small = cv2.resize(cv_img, None, fx=scale, fy=scale) if scale < 1 else cv_img
    faces = get_face_model().get(small)
    for det in faces:
        person_id, _ = match_person(conn, np.asarray(det.normed_embedding, dtype=np.float32))
        new_person = False
        if person_id is None:
            with conn.cursor() as cur:
                cur.execute("INSERT INTO people (name, created_at) VALUES (NULL, NOW())")
                person_id = cur.lastrowid
                new_person = True
        fid = save_face(conn, {**m, 'media_id': m['media_id']}, small, det, person_id, frame_id=None)
        if new_person:
            # 新人物首张人脸即头像
            with conn.cursor() as cur:
                cur.execute("UPDATE people SET cover_face_id=%s WHERE id=%s AND cover_face_id IS NULL", (fid, person_id))
        link_media_person(conn, m['media_id'], person_id, fid, frame_id=None)


# ---------------- 视频处理 ----------------
def ffprobe_meta(path):
    out = subprocess.run(
        ['ffprobe', '-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams', path],
        capture_output=True, text=True, timeout=120)
    info = json.loads(out.stdout or '{}')
    fmt = info.get('format', {})
    duration = float(fmt.get('duration') or 0)
    taken_at = None
    ct = fmt.get('tags', {}).get('creation_time')
    if ct:
        try:
            taken_at = datetime.fromisoformat(ct.replace('Z', '+00:00')).replace(tzinfo=None)
        except ValueError:
            pass
    vcodec = None
    for s in info.get('streams', []):
        if s.get('codec_type') == 'video':
            vcodec = s.get('codec_name')
            if not duration:
                duration = float(s.get('duration') or 0)
            w, h = s.get('width'), s.get('height')
    return duration, taken_at, vcodec, (locals().get('w'), locals().get('h'))


def video_playable(vcodec, container):
    return vcodec in ('h264', 'hevc') and container in ('mp4', 'mov', 'm4v')


def scene_times(path, cap=200):
    """FFmpeg 场景切换时间点（用于自适应补帧）"""
    try:
        r = subprocess.run(
            ['ffmpeg', '-i', path, '-vf', "select='gt(scene,0.35)',showinfo", '-an', '-f', 'null', '-'],
            capture_output=True, text=True, timeout=600)
        times = []
        for line in r.stderr.splitlines():
            if 'pts_time:' in line:
                try:
                    times.append(float(line.split('pts_time:')[1].split()[0]))
                except (ValueError, IndexError):
                    pass
        return times[:cap]
    except Exception as e:
        log('scene detect warn:', e)
        return []


def plan_frames(duration, scenes):
    """自适应抽帧计划：基础网格(8s) + 场景变化补帧，去重排序，封顶 MAX_FRAMES"""
    base = [i * FRAME_INTERVAL for i in range(int(max(0, duration) / FRAME_INTERVAL) + 1)]
    extra = [t + 0.5 for t in scenes]  # 场景切换后 0.5s 取帧
    all_t = sorted(set(round(t, 2) for t in base + extra if 0 <= t < max(0.1, duration - 0.1)))
    return all_t[:MAX_FRAMES]


def extract_frame(path, t, out_path):
    ensure_parent(out_path)
    subprocess.run(['ffmpeg', '-y', '-ss', str(t), '-i', path, '-frames:v', '1', '-q:v', '3', out_path],
                   capture_output=True, timeout=120)


def process_video(conn, m):
    abs_path = os.path.join(MEDIA_ROOT, m['original_path'])
    container = (m['name'] or '').rsplit('.', 1)[-1].lower()
    duration, taken_at, vcodec, wh = ffprobe_meta(abs_path)
    playable = 1 if video_playable(vcodec, container) else 0

    # 封面
    cover_rel = f"covers/{date_dir()}/{m['sha256']}.jpg"
    cover_abs = os.path.join(DERIVED_DIR, cover_rel)
    extract_frame(abs_path, min(1.0, max(0.0, duration / 2)), cover_abs)
    thumb_rel = cover_rel.replace('covers/', 'thumbs/', 1)
    thumb_abs = os.path.join(DERIVED_DIR, thumb_rel)
    ensure_parent(thumb_abs)
    if os.path.exists(cover_abs):
        im = Image.open(cover_abs).convert('RGB')
        im.thumbnail((800, 800), Image.LANCZOS)
        im.save(thumb_abs, 'JPEG', quality=82)

    with conn.cursor() as cur:
        cur.execute("""UPDATE media SET taken_at=COALESCE(taken_at,%s), duration_sec=%s, width=%s, height=%s,
                       playable=%s, thumb_path=%s, cover_path=%s WHERE id=%s""",
                    (taken_at, round(duration) if duration else None,
                     wh[0] if wh else None, wh[1] if wh else None,
                     playable, 'derived/' + thumb_rel, 'derived/' + cover_rel, m['media_id']))

    if not duration or duration <= 0:
        return

    # 自适应抽帧
    scenes = scene_times(abs_path)
    frames = plan_frames(duration, scenes)
    model = get_face_model()
    import cv2
    for i, t in enumerate(frames):
        rel = f"frames/{date_dir()}/{m['sha256']}/f{i:04d}.jpg"
        abs_f = os.path.join(DERIVED_DIR, rel)
        extract_frame(abs_path, t, abs_f)
        if not os.path.exists(abs_f):
            continue
        with conn.cursor() as cur:
            cur.execute("""INSERT INTO video_frames (media_id, frame_index, seconds, path, source, created_at)
                           VALUES (%s,%s,%s,%s,%s,NOW())""",
                        (m['media_id'], i, round(t, 2), 'derived/' + rel,
                         'scene' if any(abs(t - s) < 1.2 for s in scenes) else 'base'))
            frame_id = cur.lastrowid
        img = cv2.imread(abs_f)
        if img is None:
            continue
        scale = min(1.0, 1280 / max(img.shape[:2]))
        small = cv2.resize(img, None, fx=scale, fy=scale) if scale < 1 else img
        for det in model.get(small):
            person_id, _ = match_person(conn, np.asarray(det.normed_embedding, dtype=np.float32))
            new_person = False
            if person_id is None:
                with conn.cursor() as cur:
                    cur.execute("INSERT INTO people (name, created_at) VALUES (NULL, NOW())")
                    person_id = cur.lastrowid
                new_person = True
            fid = save_face(conn, m, small, det, person_id, frame_id=frame_id)
            if new_person:
                with conn.cursor() as cur:
                    cur.execute("UPDATE people SET cover_face_id=%s WHERE id=%s AND cover_face_id IS NULL", (fid, person_id))
            # 关键规则：每一帧识别到的全部人物都关联到该视频
            link_media_person(conn, m['media_id'], person_id, fid, frame_id=frame_id)


# ---------------- 主循环 ----------------
def main():
    import sys
    log('AI Worker 启动（串行单任务）。阈值=%s 帧距=%ss 上限=%s帧 stdout=%s' % (FACE_THRESHOLD, FRAME_INTERVAL, MAX_FRAMES, sys.stdout.encoding))
    while True:
        conn = None
        task = None
        try:
            conn = db()
            task = claim_task(conn)
            if not task:
                time.sleep(POLL_INTERVAL)
                continue
            m = task
            log(f"任务 #{task['task_id']} media={m['media_id']} type={m['type']} name={m['name']}")
            set_media_status(conn, m['media_id'], 'processing')
            if m['type'] == 'photo':
                process_photo(conn, m)
            else:
                process_video(conn, m)
            # 默认备注行（人工确认流程起点）
            with conn.cursor() as cur:
                cur.execute("""INSERT IGNORE INTO media_notes (media_id, title, body, edit_state, created_at, updated_at)
                               VALUES (%s, %s, '', 'ai_draft', NOW(), NOW())""", (m['media_id'], (m['name'] or '').rsplit('.', 1)[0]))
            finish_task(conn, task['task_id'], m['media_id'], 'done')
            log(f"任务 #{task['task_id']} 完成")
        except KeyboardInterrupt:
            log('退出'); return
        except Exception as e:
            tb = traceback.format_exc()
            log('任务失败:', e, '\n', tb)
            if conn and task:
                try:
                    if task['attempts'] < MAX_ATTEMPTS:
                        retry_task(conn, task['task_id'], task['media_id'], str(e))
                        log(f"任务 #{task['task_id']} 将重试（第 {task['attempts'] + 1} 次）")
                    else:
                        finish_task(conn, task['task_id'], task['media_id'], 'failed', str(e))
                        log(f"任务 #{task['task_id']} 最终失败")
                except Exception:
                    log('回写失败状态时出错:', traceback.format_exc())
        finally:
            if conn:
                conn.close()


if __name__ == '__main__':
    main()
