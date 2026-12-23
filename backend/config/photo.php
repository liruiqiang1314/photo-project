<?php

return [
    // 单分片大小（MB）。init 计算分片数与 chunk() 边界校验均以此为准
    'chunk_size_mb' => env('CHUNK_SIZE_MB', 5),
    // 单文件总大小上限（GB）
    'max_upload_gb' => env('MAX_UPLOAD_GB', 20),
    // 存储路径（测试可通过 config() 注入隔离目录）
    'media_root' => env('MEDIA_ROOT', '/data/media'),
    'upload_tmp' => env('UPLOAD_TMP', storage_path('app/upload-tmp')),
];
