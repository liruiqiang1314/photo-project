FROM python:3.11-slim

# ffmpeg：视频元数据/封面/抽帧；build-essential：insightface 源码编译
RUN apt-get update && apt-get install -y --no-install-recommends \
    ffmpeg build-essential g++ python3-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY main.py .

# 非 root 运行（媒体卷挂载需可写）
CMD ["python", "-u", "main.py"]
