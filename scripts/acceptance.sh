#!/usr/bin/env bash
# photo-project 最小验收脚本（需 docker compose up 后运行）
# 用法: bash scripts/acceptance.sh [BASE_URL]  默认 http://localhost:8000
set -e
BASE="${1:-http://localhost:8000}"
EMAIL="${ADMIN_EMAIL:-admin@example.com}"
PASS="${ADMIN_PASSWORD:-change-me-now}"
JAR=$(mktemp)
pass=0; fail=0
ok(){ echo "✅ $1"; pass=$((pass+1)); }
bad(){ echo "❌ $1"; fail=$((fail+1)); }

# 1) 登录页可达 + 未登录跳转
curl -s -o /dev/null "$BASE/login" && ok "登录页可达" || bad "登录页不可达"
CODE=$(curl -s -o /dev/null -w "%{http_code}" "$BASE/timeline")
[ "$CODE" = "302" ] && ok "未登录访问 /timeline 跳转($CODE)" || bad "未登录跳转异常($CODE)"

# 2) 登录（先取登录页 token，登录成功后从受保护页取新 token）
TOKEN=$(curl -s -c "$JAR" "$BASE/login" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
RES=$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w "%{http_code}" -X POST "$BASE/login" \
  -H "Content-Type: application/json" -H "X-CSRF-TOKEN: $TOKEN" \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASS\"}")
[ "$RES" = "302" ] && ok "登录成功(302)" || bad "登录失败($RES)"
# 登录后 session 重建 → 重新取 CSRF token
TOKEN=$(curl -s -b "$JAR" "$BASE/vr" | grep -o 'csrf-token" content="[^"]*"' | head -1 | sed 's/.*content="//;s/"//')
[ -n "$TOKEN" ] && ok "获取会话 CSRF token" || bad "CSRF token 获取失败"

# 3) 默认入口 VR / 时间线
curl -s -b "$JAR" -o /dev/null "$BASE/vr" && ok "VR 默认入口可达" || bad "VR 不可达"
curl -s -b "$JAR" "$BASE/timeline" | grep -q "时间线" && ok "时间线渲染" || bad "时间线异常"

# 4) 小文件上传（init→chunk→complete→重复检测），内容每次唯一
CONTENT="photo-project-acceptance-$(date +%s)"
SIZE=${#CONTENT}
SHA=$(printf '%s' "$CONTENT" | sha256sum | cut -d' ' -f1)
INIT=$(curl -s -b "$JAR" -H "Content-Type: application/json" -H "X-CSRF-TOKEN: $TOKEN" \
  -d "{\"name\":\"acc.txt\",\"size\":$SIZE,\"sha256\":\"$SHA\"}" "$BASE/uploads/init")
echo "$INIT" | grep -q '"duplicate":false' && ok "上传 init" || bad "init 异常: $INIT"
SID=$(echo "$INIT" | grep -o '"session_id":[0-9]*' | cut -d: -f2)
printf '%s' "$CONTENT" > /tmp/acc-chunk.bin
curl -s -b "$JAR" -H "X-CSRF-TOKEN: $TOKEN" -H "Content-Type: application/octet-stream" \
  --data-binary @/tmp/acc-chunk.bin -X PUT "$BASE/uploads/$SID/chunk/0" | grep -q '"received":1' && ok "分片上传" || bad "分片失败"
COMPLETE=$(curl -s -b "$JAR" -H "X-CSRF-TOKEN: $TOKEN" -X POST "$BASE/uploads/$SID/complete")
echo "$COMPLETE" | grep -q '"ok":true' && ok "完成入库+任务入队" || bad "complete 失败: $COMPLETE"
MEDIA_ID=$(echo "$COMPLETE" | grep -o '"media_id":[0-9]*' | cut -d: -f2)
curl -s -b "$JAR" -H "Content-Type: application/json" -H "X-CSRF-TOKEN: $TOKEN" \
  -d "{\"name\":\"acc-copy.txt\",\"size\":$SIZE,\"sha256\":\"$SHA\"}" "$BASE/uploads/init" | grep -q '"duplicate":true' \
  && ok "重复检测（sha256 秒传）" || bad "重复检测失败"

# 5) 缩略图（Worker 处理后才 200；此处仅检查路由不 500）
CODE=$(curl -s -b "$JAR" -o /dev/null -w "%{http_code}" "$BASE/media/$MEDIA_ID/thumb")
[ "$CODE" = "200" ] || [ "$CODE" = "404" ] && ok "缩略图路由($CODE，等待Worker后应为200)" || bad "缩略图路由异常($CODE)"

# 6) 备注保存
NOTE=$(curl -s -b "$JAR" -o /dev/null -w "%{http_code}" -X POST "$BASE/media/$MEDIA_ID/note" \
  -H "X-CSRF-TOKEN: $TOKEN" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"title":"acc-note","body":"automation","edit_state":"confirmed"}')
[ "$NOTE" = "200" ] && ok "备注保存" || bad "备注保存($NOTE)"

# 7) 2D fallback 链接存在于 VR 页
curl -s -b "$JAR" "$BASE/vr" | grep -q "timeline" && ok "VR 页含 2D fallback 链接" || bad "缺少 fallback"

echo "-----------------------------"
echo "通过 $pass / 失败 $fail"
[ "$fail" = "0" ]
