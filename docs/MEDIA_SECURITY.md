# Stage 7.5.1 — private media and upload hardening

> Stage 7.5.2 supersedes the video-specific behavior below. See [VIDEO_SECURITY.md](VIDEO_SECURITY.md).

## Threat model

An authenticated creator may submit arbitrary multipart data, forged MIME
headers, malformed images, oversized or highly compressed files and many
uploads. Authentication, CSRF and object-level authorization from stages 7.3–7.4
remain in force. We do not use the original filename for storage.

## Server-side limits

All byte limits are binary (MiB = 1,048,576 bytes). The values live in
`backend/config/media.php`.

| Control | Default |
| --- | --- |
| Avatar input and stored bytes | 4 MiB |
| Avatar dimensions | each side ≤ 2048, total ≤ 4 million pixels |
| Quest image input and stored bytes | 8 MiB |
| Quest image dimensions | each side ≤ 4096, total ≤ 12 million pixels |
| Quest video input and stored bytes | 20 MiB |
| All task media in one quest (both input and stored sum) | 40 MiB |
| Existing stored quest media per creator | 200 MiB |
| Number of quests per creator | 100 |
| Tasks per quest | 30 |
| HTTP POST body size (profile / quest) | 5 / 42 MiB |
| Profile/quest POST requests combined | 30/min per user, 60/min per IP |

The byte and dimension caps are conservative design defaults, not an estimate
of the server's total or available capacity. The avatar is accounted separately
from the quest media quota. The backend checks the post-rewrite size as well
as the original. The frontend hints are not security controls.

## Processing and storage

- Laravel validates basic multipart shape, allowed MIME and file size before the
  service runs. Fileinfo independently identifies actual bytes, and the
  service checks matching extensions. JPEG (JPG/JPEG), PNG and WebP are
  accepted as images. SVG, GIF and other formats are not accepted.
- GD checks bounded dimensions before decoding, rejects decoder failures and
  warnings, then encodes fresh pixels in the same format. It preserves pixel
  dimensions (no rescaling) and alpha for PNG/WebP, but discards original
  metadata and trailing bytes. JPEG and WebP are re-encoded with loss.
- EXIF orientation is not copied. The region-picker CSS requests raw pixel
  orientation to align its coordinates with the stored image; validate mobile
  photographs in the target browser, and pre-rotate/resave them if necessary.
  Animated images are not supported as animations.
- MP4/WebM remain available for ordinary tasks. They are **not** decoded or
  transcoded here; only MIME, extension, initial container signature and size
  are checked. The security boundary is not equivalent to image rewriting.
  Stage 7.5.2 should add isolated video processing, track/codec constraints,
  duration/resolution limits, timeouts and further security tests.
- File names are 160-bit random values with server-assigned extensions. Files
  reside under `storage/app/private/avatars` or `quest-media`. The local
  disk's automatic serving route is disabled. Do not link the private root into
  the public directory.
- The posting services lock the account row inside a transaction. Quest media
  quota is calculated from the creator's existing referenced files, including
  previously uploaded files; the service never scans another creator's media
  for this quota. A damaged storage reference needs operator repair. The
  account quest cap bounds the normal scan. PostgreSQL row locking serializes
  quota checks across sessions; SQLite can instead fail on database lock
  contention. Production concurrency needs its own test.
- Failed creates clean up newly written media; failed avatar updates keep the
  previous avatar. Old avatars are removed after successful updates. Database
  and filesystem are not a distributed transaction: abrupt process termination
  or storage failures can still leave orphaned files. Monitor and reconcile
  them with an operator-controlled maintenance process.
- Downloads still require existing Policies and are restricted to their own
  directory, safe path shape and allowed content type. Responses declare a
  safe MIME, fixed filename, no-store, nosniff, same-origin resource policy and
  a sandbox CSP. Existing stored images are not automatically rewritten;
  legacy files with invalid MIME/path now return 404.

## Setup for Windows/MSYS2 UCRT64

Enable the PHP GD extension (with JPEG, PNG and WebP support) in the currently
loaded `php.ini`. For this project's PHP ZIP installation:

```bash
cd /c/Tools/php84
sed -i -E 's/^;extension=gd$/extension=gd/' php.ini
php --ri gd
```

Configure the active PHP settings consistently with `backend/dev.ini`:

```ini
upload_max_filesize=20M
post_max_size=42M
max_file_uploads=32
max_input_vars=3000
memory_limit=256M
```

Restart any running PHP server. The dev Dockerfile builds GD with JPEG/WebP
support. Rebuild the backend image if using Compose.

The Laravel middleware checks the declared request length; PHP has already
parsed multipart data before the application executes. Enforce actual request
body limits and timeouts at the reverse proxy/web server, including requests
without Content-Length. PHP should also enforce its own post/upload limits
before parsing. A 413 response denotes a body too large; a 422 response denotes
an invalid file/size/quota. Authentication is still required.

## Verification and remaining risks

Run `php artisan test` (GD is now required for the fixture generation and
image processing) and `npm run build`. No database migration is required.
The video test fixtures were generated locally with FFmpeg from a black 16×16
frame; they are synthetic, not external content.

These controls are defense in depth, not an antivirus or a guarantee against
parser vulnerabilities. Keep PHP/GD and the OS patched. Production needs
malware scanning or isolated processing where appropriate, aggregate disk
space limits, per-host worker/concurrency and memory limits, media download
rate/bandwidth limits, and proxy-level request size/rate controls. Per-user
quotas alone do not bound storage across all accounts.

Reference: https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html
