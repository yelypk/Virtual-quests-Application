# Stage 7.5.2 — isolated video normalization

## Motivation and architecture

An authenticated uploader is not a trusted source of media bytes. Stage 7.5.1
used MIME, extension and signature checks for MP4/WebM, but copied original
video bytes into private storage. This stage removes that fallback.

Laravel validates the upload, counts video tasks and checks the account quota.
It creates a random temporary job in a dedicated spool, then waits for the
worker's result. Only after successful normalization does it open the quest
creation database transaction, lock the owner's row and enforce the final
storage quota. The worker reads the job, probes the limited input, re-encodes
video/audio and checks the new MP4 before publishing a result atomically.
No user filename, URL or shell command is passed to FFmpeg.

The default Compose worker runs as UID/GID 10001, with no network, no Docker
socket, no app directory, database credentials or private media mount, a
read-only root filesystem, all capabilities dropped, no-new-privileges,
512 MiB RAM, two CPUs, 64 processes and 64 MiB temporary filesystem. The
init service sets the named spool volume's group permissions; the backend
uses the same volume. No listening HTTP endpoint exists. This is container
isolation, not a virtual machine or proof against all kernel/decoder bugs.

## Limits and formats

| Control | Default |
| --- | --- |
| Accepted input | MP4 (H.264), WebM (VP8/VP9); optional AAC/Opus/Vorbis audio |
| Raw video size | 20 MiB |
| Videos per quest | 1 |
| Reported duration | > 0 and ≤ 30 seconds |
| Input dimensions | each side ≤ 1920, ≤ 2,073,600 pixels |
| Reported input average frame rate | ≤ 60 fps |
| Streams | one video, at most one audio; no attached picture, subtitle/data/extra stream |
| Audio input | 1–2 channels, 8–48 kHz |
| Output | MP4 with H.264/yuv420p, optional AAC stereo, up to 720p (portrait allowed), 30 fps |
| Stored output | ≤ 8 MiB |
| Probe, encode, verify deadlines | 4 s, 20 s, 4 s |
| Laravel wait deadline | 35 s |
| Shared processing lock | 90 s, one in-flight job per app |

The average frame-rate/duration metadata is not a guarantee about every packet;
the processing timeout, decoder allocation/pixel options, output duration cap
and independent output probe provide additional bounds. A forced demuxer,
codec allowlist, local-file protocol allowlist and disabled MOV external
references avoid FFmpeg's general-purpose URL and playlist handling.
The encoder maps only the intended video/audio, discards input tags and
chapters and writes a new container. It may lose quality, rotate/rescale
pixels, resample audio or reject atypical otherwise-valid clips.

## Failure and legacy media

- Invalid videos, disabled codecs, dimensions, duration, stream count or decode
  failures produce 422; there is no fallback to the original bytes.
- An unconfigured/unavailable/busy worker or invalid worker output returns 503
  with Retry-After. No quest or earlier task media is persisted.
- Successful output receives a video-v1-<random>.mp4 name, and is served
  only through the existing Policies. Earlier video paths are quarantined:
  downloads return 404 and attempt resources omit their URLs. The old files
  are not deleted. To use them again, recreate the quest with normalized
  video (there is no automatic migration or edit endpoint yet).
- All image flows remain available when video processing is disabled.
- The spool is not a public/private media disk and must never be under a
  webroot. Its contents are transient. Laravel removes its job files on
  success/failure/timeout; the worker removes abandoned known job files older
  than 5 minutes. If a job crashes mid-processing, cleanup is best effort.

The worker is trusted to construct valid output; Laravel checks its file
identity, result size, MIME and signature, not an independent second decode.
A compromised worker could supply malicious video within this contract.
Keep FFmpeg/Python/container runtime patched. A hostile or multi-tenant
production setting may need stronger per-job sandboxing, mandatory scanning,
asynchronous processing, monitoring and aggregate spool/media storage limits.
The shared lock is a cap for one app/spool, not a global cluster quota across
misconfigured independent cache stores.

## Local development without a worker

The normal Laravel PHP feature tests mock the worker's result contract and
exercise missing/busy/timed-out spool behavior. No extra PHP extension,
database migration, Python or Docker is needed to run these tests.

## Run the isolated worker

Full Compose:
~~~bash
docker compose up --build
~~~

For host-running PHP on Windows with Docker Desktop (only worker container):
~~~bash
mkdir -p backend/storage/app/video-spool
docker compose -f compose.video-local.yaml up --build
~~~

In backend/.env, configure the absolute host path:
~~~dotenv
VIDEO_SPOOL_DIR=C:/Projects/quest-app-project/backend/storage/app/video-spool
~~~
Then run php artisan config:clear and restart Laravel. Confirm
backend/storage/app/video-spool/worker.ready exists and is refreshed
while the worker is idle. The host directory must permit the non-root
container user to read/write (check Docker Desktop file sharing and access).
Do not mount the whole repository in the worker. For Linux full Compose
the named-volume init service configures permissions; host bind permissions
are platform-specific.

If Docker is unavailable, the worker code can be tested with trusted
synthetic clips on a development machine with Python 3 and FFmpeg/ffprobe:
~~~bash
cd video-worker
python -m unittest -v test_worker.py
~~~
Running python video-worker/worker.py --spool backend/storage/app/video-spool
directly from the repository root is a **native development-only** option,
not isolation; avoid untrusted input in this mode. Set the same
VIDEO_SPOOL_DIR for connection tests. To disable video uploads remove
that environment setting and clear config cache. A 503 in that state is
intentional.

With a dedicated test worker running, repeat the real Laravel integration
check (do not share its spool with an active application):
~~~bash
cd backend
php artisan test tests/Integration/VideoWorkerTest.php
~~~

PHP's maximum request execution time and the reverse proxy timeout need to
allow the worker deadline plus application overhead (e.g. 60 s in development),
while maintaining independent request size and worker concurrency limits.

## References

- https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html
- https://ffmpeg.org/ffmpeg-protocols.html
- https://ffmpeg.org/ffprobe.html
- https://docs.docker.com/reference/compose-file/services/
