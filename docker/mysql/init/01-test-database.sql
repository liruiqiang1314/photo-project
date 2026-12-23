-- 测试环境初始化：独立测试库（与生产库完全隔离），仅首次建库时执行
-- 用 photo 用户管理测试库（Laravel RefreshDatabase 会在此库反复建/删表）
CREATE DATABASE IF NOT EXISTS photo_project_test
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON photo_project_test.* TO CURRENT_USER;
FLUSH PRIVILEGES;
