#!/usr/bin/env python3
"""Pinned FFmpeg/FFprobe build; output is local, never a committed executable.

The lab profile is intentionally small. Production retains FFmpeg's default
codecs, demuxers, muxers and filters and accepts extra configure flags for site
GPU/external-codec dependencies. A lab build is NOT a production codec bundle.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import shutil
import subprocess
import tarfile
import urllib.request

from patch import apply

HERE = Path(__file__).resolve().parent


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
    if not archive.exists():
        with urllib.request.urlopen(lock["url"], timeout=60) as response, archive.open("xb") as output:
            while block := response.read(1024 * 1024):
                output.write(block)
    if hashlib.sha256(archive.read_bytes()).hexdigest() != lock["sha256"]:
        raise SystemExit("FFmpeg source archive checksum mismatch")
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
