#!/usr/bin/env python3
"""Pinned FFmpeg/FFprobe build; output is local, never a committed executable.

The lab profile is intentionally small. Production retains FFmpeg's default
codecs, demuxers, muxers and filters and accepts extra configure flags for site
GPU/external-codec dependencies. A lab build is NOT a production codec bundle.
"""
import argparse
import errno
import hashlib
import http.client
import json
import os
from pathlib import Path, PurePosixPath
import shutil
import socket
import ssl
import subprocess
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

from patch import apply

HERE = Path(__file__).resolve().parent
SOURCE_DOWNLOAD_ATTEMPTS = 3
SOURCE_DOWNLOAD_TIMEOUT = 25.0
SOURCE_DOWNLOAD_BACKOFF = (1.0, 2.0)


def _source_sha256(path):
    digest = hashlib.sha256()
    with path.open("rb") as source:
        while block := source.read(1024 * 1024):
            digest.update(block)
    return digest.hexdigest()


def _cached_source(archive, expected_sha256):
    if archive.is_symlink() or not archive.is_file():
        raise SystemExit("FFmpeg source archive must be a regular file")
    if _source_sha256(archive) != expected_sha256:
        raise SystemExit("FFmpeg source archive checksum mismatch")
    return archive


def _transient_source_error(error):
    if isinstance(error, urllib.error.HTTPError):
        return error.code in {429, 502, 503, 504}
    if isinstance(error, urllib.error.URLError):
        return _transient_source_error(error.reason)
    if isinstance(error, ssl.SSLCertVerificationError):
        return False
    if isinstance(error, (TimeoutError, ConnectionError, http.client.IncompleteRead,
                          http.client.RemoteDisconnected, ssl.SSLEOFError)):
        return True
    if isinstance(error, socket.gaierror):
        return error.errno == socket.EAI_AGAIN
    return isinstance(error, OSError) and error.errno in {
        errno.ETIMEDOUT, errno.ECONNRESET, errno.ECONNABORTED, errno.ECONNREFUSED,
        errno.ENETUNREACH, errno.EHOSTUNREACH, errno.ENETRESET, errno.EPIPE,
    }


def download_source(archive, url, expected_sha256):
    """Fetch only the locked URL; publish a complete, pinned archive exclusively.

    Each retry starts a fresh private file. A cached archive, including a bad
    one requiring operator review, is never replaced or removed by this helper.
    """
    archive = Path(archive)
    if archive.exists() or archive.is_symlink():
        return _cached_source(archive, expected_sha256)
    origin = urllib.parse.urlsplit(url)
    if (origin.scheme != "https" or not origin.hostname or origin.username is not None
            or origin.password is not None or origin.fragment):
        raise ValueError("A locked HTTPS source URL is required")
    if (not isinstance(expected_sha256, str) or len(expected_sha256) != 64
            or any(char not in "0123456789abcdef" for char in expected_sha256)):
        raise ValueError("A pinned SHA-256 source checksum is required")
    for attempt in range(SOURCE_DOWNLOAD_ATTEMPTS):
        temporary = None
        try:
            deadline = time.monotonic() + SOURCE_DOWNLOAD_TIMEOUT
            digest = hashlib.sha256()
            received = 0
            with tempfile.NamedTemporaryFile(mode="wb", dir=archive.parent,
                                             prefix="." + archive.name + "-", suffix=".part",
                                             delete=False) as output:
                temporary = Path(output.name)
                with urllib.request.urlopen(url, timeout=SOURCE_DOWNLOAD_TIMEOUT,
                                            context=ssl.create_default_context()) as response:
                    length = response.headers.get("Content-Length")
                    expected_length = int(length) if length and length.isdecimal() else None
                    while True:
                        remaining = deadline - time.monotonic()
                        if remaining <= 0:
                            raise TimeoutError("FFmpeg source download timed out")
                        # urllib's real HTTP(S) response exposes the socket here.
                        # Keep a slow partial transfer within the attempt deadline.
                        stream = getattr(getattr(getattr(response, "fp", None), "raw", None), "_sock", None)
                        if stream is not None:
                            stream.settimeout(remaining)
                        block = response.read(1024 * 1024)
                        if time.monotonic() > deadline:
                            raise TimeoutError("FFmpeg source download timed out")
                        if not block:
                            break
                        received += len(block)
                        output.write(block)
                        digest.update(block)
                    if expected_length is not None and received != expected_length:
                        raise http.client.IncompleteRead(b"", max(0, expected_length - received))
                output.flush()
                os.fsync(output.fileno())
            if digest.hexdigest() != expected_sha256:
                raise SystemExit("FFmpeg source archive checksum mismatch")
            try:
                os.link(temporary, archive)
            except FileExistsError:
                return _cached_source(archive, expected_sha256)
            return archive
        except (OSError, http.client.HTTPException) as error:
            transient = _transient_source_error(error)
            if isinstance(error, urllib.error.HTTPError):
                error.close()
            if not transient or attempt + 1 == SOURCE_DOWNLOAD_ATTEMPTS:
                raise
        finally:
            if temporary is not None:
                temporary.unlink(missing_ok=True)
        time.sleep(SOURCE_DOWNLOAD_BACKOFF[attempt])


def extract_source(archive, destination, expected_root, *, use_data_filter=True):
    """Validate every member before writing anything, including on Python3.10.

    FFmpeg's pinned source archive needs only regular files and directories.
    Refusing all links and special files keeps the legacy extraction path small
    and prevents a later member from following an earlier archive symlink.
    """
    destination = Path(destination).resolve()
    with tarfile.open(archive) as tar:
        members = tar.getmembers()
        known = {}
        for member in members:
            relative = PurePosixPath(member.name)
            if (not relative.parts or relative.parts[0] != expected_root or relative.is_absolute()
                    or ".." in relative.parts or "\\" in member.name
                    or not (member.isfile() or member.isdir()) or relative in known):
                raise ValueError("Unsafe or duplicate archive member")
            target = (destination / str(relative)).resolve()
            if not target.is_relative_to(destination) or target.exists() or target.is_symlink():
                raise ValueError("Archive target escapes or would replace existing work")
            known[relative] = member
        for relative in known:
            if any(parent in known and not known[parent].isdir() for parent in relative.parents):
                raise ValueError("Archive file used as a parent directory")
        if use_data_filter and hasattr(tarfile, "data_filter"):
            tar.extractall(destination, members=members, filter="data")
        else:
            # Python3.10 without the backported PEP706 filter. All targets and
            # member types were validated above; never call unsafe extractall.
            for member in members:
                target = destination / member.name
                if member.isdir():
                    target.mkdir(parents=True, exist_ok=True, mode=0o755)
                    continue
                target.parent.mkdir(parents=True, exist_ok=True, mode=0o755)
                flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
                fd = os.open(target, flags, member.mode & 0o755)
                with os.fdopen(fd, "wb") as output, tar.extractfile(member) as source:
                    shutil.copyfileobj(source, output)


def run(args, cwd, log):
    with log.open("ab") as output:
        result = subprocess.run([str(a) for a in args], cwd=cwd, stdout=output, stderr=subprocess.STDOUT)
    if result.returncode:
        raise SystemExit(f"Build command failed ({result.returncode}); inspect {log}")


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--work-dir", type=Path, required=True)
    p.add_argument("--profile", choices=["lab", "production"], default="lab")
    p.add_argument("--jobs", type=int, default=min(os.cpu_count() or 2, 8))
    p.add_argument("--configure-arg", action="append", default=[])
    args = p.parse_args()
    if os.name != "posix" or args.jobs < 1 or args.jobs > 64:
        raise SystemExit("Build under Linux; jobs must be 1..64")
    lock = json.loads((HERE / "source-lock.json").read_text(encoding="utf-8"))
    work = args.work_dir.resolve()
    if work == Path("/") or len(work.parts) < 3:
        raise SystemExit("A dedicated non-root work directory is required")
    work.mkdir(parents=True, exist_ok=True)
    archive = work / ("ffmpeg-" + lock["version"] + ".tar.xz")
    download_source(archive, lock["url"], lock["sha256"])
    sources = work / ("source-" + args.profile)
    sources.mkdir(exist_ok=True)
    source = sources / ("ffmpeg-" + lock["version"])
    if source.exists():
        raise SystemExit("Use a fresh work directory/profile; existing source is preserved")
    extract_source(archive, sources, "ffmpeg-" + lock["version"])
    patch_hashes = apply(source)
    output = work / ("bundle-" + args.profile)
    if output.exists():
        raise SystemExit("Output exists; refusing to replace a previous build")
    output.mkdir()
    log = work / (args.profile + "-build.log")
    flags = ["--disable-doc", "--disable-debug", "--enable-openssl", "--enable-version3",
             "--enable-protocol=horus", "--disable-autodetect"]
    if args.profile == "lab":
        flags += ["--disable-x86asm", "--disable-everything", "--enable-ffmpeg", "--enable-ffprobe",
                  "--enable-protocol=file,http,https,tcp,tls,crypto,data,pipe,horus",
                  "--enable-demuxer=mpegts,hls,mov,matroska,aac,mp3",
                  "--enable-muxer=null,mpegts,matroska,framehash",
                  "--enable-decoder=mpeg2video,mp2,aac,h264,pcm_s16le",
                  "--enable-parser=mpegvideo,mpegaudio,aac,h264",
                  "--enable-filter=null,anull,format,aformat,aresample,scale",
                  "--enable-encoder=wrapped_avframe,pcm_s16le"]
    # The protocol must remain enabled even if a caller adds codec flags.
    flags += args.configure_arg + ["--enable-protocol=horus"]
    run([source / "configure", *flags], source, log)
    run(["make", "-j", str(args.jobs), "ffmpeg", "ffprobe"], source, log)
    binaries = {}
    for name in ("ffmpeg", "ffprobe"):
        built = source / name
        protocols = subprocess.check_output([built, "-hide_banner", "-protocols"], text=True)
        if "horus" not in protocols.split():
            raise SystemExit(f"{name} was built without the required protocol")
        dest = output / name
        dest.write_bytes(built.read_bytes())
        dest.chmod(0o755)
        binaries[name] = {"sha256": hashlib.sha256(dest.read_bytes()).hexdigest(), "bytes": dest.stat().st_size}
    report = {"protocol_version": 1, "source": lock, "build_label": lock["build_label"],
              "profile": args.profile, "production_codec_compatibility_verified": False,
              "configure": flags, "patch_files": patch_hashes, "binaries": binaries}
    (output / "horus-build.json").write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"built": True, "profile": args.profile, "bundle": str(output), "binaries": binaries}))


if __name__ == "__main__":
    main()
