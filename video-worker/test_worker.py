"""Real FFmpeg tests using synthetic fixtures; run locally or in a test container."""
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import worker

FIXTURES = Path(__file__).resolve().parent.parent / "backend/tests/Fixtures"


class WorkerTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.directory = Path(self.tmp.name)
        self.addCleanup(self.tmp.cleanup)

    def generate(self, name, *args):
        path = self.directory / name
        subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-nostdin",
                        *args, "-y", str(path)], check=True, timeout=15)
        return path

    def test_mp4_and_webm_are_reencoded_as_h264_without_trailing_input(self):
        for kind in ("mp4", "webm"):
            with self.subTest(kind=kind):
                source = self.directory / f"source.{kind}"
                marker = b"private-original-trailing-marker"
                source.write_bytes((FIXTURES / f"media-test.{kind}").read_bytes() + marker)
                target = self.directory / f"normalized-{kind}.mp4"
                worker.normalize(source, kind, target)
                info = worker.probe(target, "mp4")
                worker.validate(info, canonical=True)
                self.assertNotIn(marker, target.read_bytes())
                self.assertNotEqual(source.read_bytes(), target.read_bytes())
                self.assertEqual(info["streams"][0]["codec_name"], "h264")

    def test_invalid_header_and_corrupt_container(self):
        for content in (b"not video", b"\x00\x00\x00\x18ftypisom" + b"\x00" * 20):
            source = self.directory / "fake.mp4"
            source.write_bytes(content)
            target = self.directory / "result.mp4"
            with self.assertRaises(worker.InvalidVideo):
                worker.normalize(source, "mp4", target)
            self.assertFalse(target.exists())

    def test_duration_limit(self):
        source = self.generate("long.mp4", "-f", "lavfi", "-i",
                               "color=s=16x16:r=1:d=31", "-c:v", "libx264", "-pix_fmt", "yuv420p")
        with self.assertRaises(worker.InvalidVideo):
            worker.normalize(source, "mp4", self.directory / "result.mp4")

    def test_dimensions_and_fps_limit(self):
        for name, color in (("wide.mp4", "color=s=1922x16:r=1:d=1"),
                            ("fast.mp4", "color=s=16x16:r=61:d=1")):
            source = self.generate(name, "-f", "lavfi", "-i", color, "-c:v", "libx264", "-pix_fmt", "yuv420p")
            with self.assertRaises(worker.InvalidVideo):
                worker.normalize(source, "mp4", self.directory / "result.mp4")

    def test_extra_video_track_is_rejected(self):
        source = self.generate("extra.mp4", "-f", "lavfi", "-i", "color=s=16x16:r=1:d=1",
                               "-map", "0:v", "-map", "0:v", "-c:v", "libx264", "-pix_fmt", "yuv420p")
        with self.assertRaises(worker.InvalidVideo):
            worker.normalize(source, "mp4", self.directory / "result.mp4")

    def test_audio_normalization_and_metadata_discard(self):
        source = self.generate("audio.webm", "-f", "lavfi", "-i", "color=s=32x32:r=15:d=1",
                               "-f", "lavfi", "-i", "sine=frequency=440:sample_rate=48000:duration=1",
                               "-c:v", "libvpx-vp9", "-c:a", "libopus", "-metadata", "title=private-source-title",
                               "-shortest")
        target = self.directory / "output.mp4"
        worker.normalize(source, "webm", target)
        info = worker.probe(target, "mp4")
        self.assertEqual([s["codec_name"] for s in info["streams"]], ["h264", "aac"])
        self.assertNotIn(b"private-source-title", target.read_bytes())

    def test_timeout_rejects_and_command_never_uses_shell(self):
        with patch("worker.subprocess.run", side_effect=subprocess.TimeoutExpired("ffprobe", 4)) as run:
            with self.assertRaises(worker.InvalidVideo):
                worker.probe(FIXTURES / "media-test.mp4", "mp4")
            args, kwargs = run.call_args
            self.assertIsInstance(args[0], list)
            self.assertNotIn("shell", kwargs)
            self.assertIn("-protocol_whitelist", args[0])

    def test_spool_publishes_result_or_rejection_under_fixed_job_names(self):
        for valid in (True, False):
            job = ("a" if valid else "b") * 32
            source = self.directory / f"{job}.input"
            source.write_bytes((FIXTURES / "media-test.mp4").read_bytes() if valid else b"invalid")
            request = self.directory / f"{job}.request"
            request.write_text("mp4", encoding="ascii")
            worker.process_job(self.directory, request)
            self.assertFalse(request.exists())
            self.assertFalse((self.directory / f"{job}.processing").exists())
            self.assertFalse((self.directory / f"{job}.result-tmp").exists())
            self.assertEqual((self.directory / f"{job}.result").exists(), valid)
            self.assertEqual((self.directory / f"{job}.invalid").exists(), not valid)


if __name__ == "__main__":
    unittest.main()
