FROM python:3.13-slim-trixie
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 10001 media && useradd --uid 10001 --gid 10001 --no-create-home media
WORKDIR /worker
COPY worker.py /worker/worker.py
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
USER 10001:10001
CMD ["python3", "/worker/worker.py", "--spool", "/spool"]
