"""Single-job video normalizer. No network server and no access to application secrets."""
import argparse
import json
import math
import os
import re
import shutil
import stat
import subprocess
import tempfile
import time
from fractions import Fraction
from pathlib import Path

MAX_INPUT = 20 * 1024 * 1024
MAX_OUTPUT = 8 * 1024 * 1024
MAX_SECONDS = 30
MAX_PIXELS = 1920 * 1080
MAX_SIDE = 1920
JOB = re.compile(r"([0-9a-f]{32})\.(request|input|processing|result|invalid|failed|result-tmp|request-tmp)")
VIDEO_CODECS = {"h264", "vp8", "vp9"}
AUDIO_CODECS = {"aac", "opus", "vorbis"}


class InvalidVideo(Exception):
    pass


def regular(path):
    try:
        return stat.S_ISREG(path.lstat().st_mode)
    except FileNotFoundError:
        return False


def duration(info):
    try:
        value = float(info["format"]["duration"])
    except (KeyError, TypeError, ValueError, OverflowError):
        raise InvalidVideo("Missing duration") from None
    if not math.isfinite(value) or not 0 < value <= MAX_SECONDS:
        raise InvalidVideo("Duration out of bounds")
    return value


def input_args(kind):
    if kind not in ("mp4", "webm"):
        raise InvalidVideo("Unsupported container")
    args = [
        "-protocol_whitelist", "file", "-format_whitelist", "mov" if kind == "mp4" else "matroska,webm",
        "-f", "mov" if kind == "mp4" else "matroska", "-max_streams", "2",
        "-codec_whitelist", "h264,vp8,vp9,aac,opus,vorbis",
        "-probesize", "5000000", "-analyzeduration", "5000000",
        "-max_pixels", str(MAX_PIXELS), "-threads", "1",
    ]
    if kind == "mp4":
        args += ["-enable_drefs", "0", "-use_absolute_path", "0"]
    return args


def probe(path, kind):
    command = [
        "ffprobe", "-v", "error", "-max_alloc", "67108864",
        *input_args(kind),
        "-show_entries",
        "format=duration:stream=codec_type,codec_name,width,height,avg_frame_rate,r_frame_rate,channels,sample_rate,pix_fmt:stream_disposition=attached_pic",
        "-of", "json", str(path),
    ]
    try:
        result = subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL, timeout=4, check=True)
        if len(result.stdout) > 16 * 1024:
            raise InvalidVideo("Invalid probe output")
        return json.loads(result.stdout)
    except (subprocess.CalledProcessError, subprocess.TimeoutExpired, json.JSONDecodeError):
        raise InvalidVideo("Unable to inspect video") from None


def validate(info, canonical=False):
    duration(info)
    streams = info.get("streams", [])
    video = [s for s in streams if s.get("codec_type") == "video"]
    audio = [s for s in streams if s.get("codec_type") == "audio"]
    if len(video) != 1 or len(audio) > 1 or len(streams) != len(video) + len(audio):
        raise InvalidVideo("Unsupported stream layout")
    v = video[0]
    if v.get("disposition", {}).get("attached_pic") or v.get("codec_name") not in ({"h264"} if canonical else VIDEO_CODECS):
        raise InvalidVideo("Unsupported video codec")
    try:
        w, h = int(v["width"]), int(v["height"])
        rate = Fraction(v.get("avg_frame_rate") or "0/1") if v.get("avg_frame_rate") != "0/0" else Fraction(0)
        if not rate:
            rate = Fraction(v["r_frame_rate"])
    except (KeyError, TypeError, ValueError, ZeroDivisionError):
        raise InvalidVideo("Invalid video stream") from None
    side, pixels, fps = (1280, 1280 * 720, 30) if canonical else (MAX_SIDE, MAX_PIXELS, 60)
    if not (2 <= w <= side and 2 <= h <= side and w * h <= pixels and 0 < rate <= fps):
        raise InvalidVideo("Video dimensions or frame rate out of bounds")
    if canonical and v.get("pix_fmt") != "yuv420p":
        raise InvalidVideo("Invalid output pixel format")
    if audio:
        a = audio[0]
        try:
            channels, sample_rate = int(a["channels"]), int(a["sample_rate"])
        except (KeyError, TypeError, ValueError):
            raise InvalidVideo("Invalid audio stream") from None
        if a.get("codec_name") not in ({"aac"} if canonical else AUDIO_CODECS) or not (1 <= channels <= 2 and 8000 <= sample_rate <= 48000):
            raise InvalidVideo("Unsupported audio codec or parameters")


def signature(path, kind):
    with path.open("rb") as f:
        header = f.read(16)
    return (kind == "mp4" and len(header) == 16 and header[4:8] == b"ftyp") or (
        kind == "webm" and header.startswith(b"\x1a\x45\xdf\xa3"))


def normalize(source, kind, output):
    if not regular(source) or not 0 < source.stat().st_size <= MAX_INPUT or not signature(source, kind):
        raise InvalidVideo("Invalid input file")
    validate(probe(source, kind))
    # Fixed argv, forced demuxer, no metadata/chapters/extra tracks, limited resources.
    filters = ("scale=w='min(iw,if(gte(iw,ih),1280,720))':h='min(ih,if(gte(iw,ih),720,1280))'"
               ":force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1,fps=30")
    command = [
        "ffmpeg", "-nostdin", "-hide_banner", "-loglevel", "error", "-xerror", "-max_alloc", "67108864",
        "-filter_threads", "1", *input_args(kind), "-err_detect", "explode", "-i", str(source),
        "-map", "0:v:0", "-map", "0:a:0?", "-map_metadata", "-1", "-map_chapters", "-1", "-sn", "-dn",
        "-vf", filters, "-c:v", "libx264", "-threads:v", "1", "-preset", "veryfast", "-crf", "24",
        "-maxrate", "1500k", "-bufsize", "3000k", "-pix_fmt", "yuv420p",
        "-c:a", "aac", "-threads:a", "1", "-ac", "2", "-ar", "48000", "-b:a", "96k",
        # Cap processing even if container duration lies; post-probe rejects overlong output.
        "-t", "30.1", "-fs", str(MAX_OUTPUT + 1), "-movflags", "+faststart", "-f", "mp4", "-n", str(output),
    ]
    try:
        subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                       stderr=subprocess.DEVNULL, timeout=20, check=True)
    except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
        raise InvalidVideo("Unable to transcode video") from None
    if not regular(output) or not 0 < output.stat().st_size <= MAX_OUTPUT or not signature(output, "mp4"):
        raise InvalidVideo("Invalid output file")
    validate(probe(output, "mp4"), canonical=True)


def publish_bytes(path, data):
    # Exclusive creation prevents following an existing link or overwriting a job.
    temporary = path.with_name(path.name + "-tmp")
    try:
        with temporary.open("xb") as f:
            f.write(data)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def process_job(spool, request):
    job = request.name.split(".")[0]
    claim = spool / f"{job}.processing"
    try:
        request.rename(claim)
    except FileNotFoundError:
        return
    try:
        if not regular(claim) or not 0 < claim.stat().st_size <= 4:
            raise InvalidVideo("Invalid request")
        kind = claim.read_text("ascii")
        if kind not in ("mp4", "webm"):
            raise InvalidVideo("Invalid request")
        incoming = spool / f"{job}.input"
        if not regular(incoming) or not 0 < incoming.stat().st_size <= MAX_INPUT:
            raise InvalidVideo("Invalid input")
        # All codec work happens in a temporary directory, not in shared storage.
        with tempfile.TemporaryDirectory(prefix="quest-video-") as directory:
            source = Path(directory) / "input"
            output = Path(directory) / "output.mp4"
            with incoming.open("rb") as f:
                data = f.read(MAX_INPUT + 1)
            if len(data) > MAX_INPUT:
                raise InvalidVideo("Input too large")
            source.write_bytes(data)
            del data
            normalize(source, kind, output)
            if regular(claim):
                publish_bytes(spool / f"{job}.result", output.read_bytes())
    except InvalidVideo:
        if regular(claim):
            (spool / f"{job}.invalid").touch(exist_ok=False)
    except (OSError, UnicodeError, ValueError):
        if regular(claim):
            (spool / f"{job}.failed").touch(exist_ok=False)
    finally:
        claim.unlink(missing_ok=True)


def run(spool):
    if not spool.is_dir():
        raise SystemExit("Spool must exist")
    if not shutil.which("ffmpeg") or not shutil.which("ffprobe"):
        raise SystemExit("FFmpeg and ffprobe are required")
    os.umask(0o007)
    while True:
        # Heartbeat is only a readiness hint, never an authorization credential.
        ready = spool / "worker.ready"
        temp = spool / "worker-ready-tmp"
        temp.unlink(missing_ok=True)
        temp.touch(exist_ok=False)
        os.replace(temp, ready)
        for path in spool.iterdir():
            match = JOB.fullmatch(path.name)
            if not match:
                continue
            try:
                if time.time() - path.lstat().st_mtime > 300:
                    path.unlink(missing_ok=True)
                elif match.group(2) == "request" and regular(path):
                    process_job(spool, path)
            except FileNotFoundError:
                continue
            except OSError:
                # Do not emit paths, decoder diagnostics or upload contents.
                print("Video spool operation failed", flush=True)
        time.sleep(0.2)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--spool", type=Path, required=True)
    args = parser.parse_args()
    run(args.spool.resolve())
