#!/usr/bin/env python3
"""Apply the reviewed protocol to the exact source archive in source-lock.json."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil

HERE = Path(__file__).resolve().parent
PENDING = {}


def replace(path, old, new, count=1):
    text = PENDING.get(path, path.read_text(encoding="utf-8"))
    if text.count(old) != count:
        raise SystemExit(f"Pinned-source patch mismatch: {path.name}")
    PENDING[path] = text.replace(old, new)


def apply(source):
    source = Path(source).resolve()
    marker = source / ".horus-protocol-patched.json"
    if marker.exists():
        raise SystemExit("Refusing to patch an already modified source directory")
    PENDING.clear()
    replace(source / "libavformat/protocols.c", "extern const URLProtocol ff_hls_protocol;",
            "extern const URLProtocol ff_horus_protocol;\nextern const URLProtocol ff_hls_protocol;")
    replace(source / "libavformat/Makefile", "OBJS-$(HAVE_LIBC_MSVCRT)",
            "OBJS-$(CONFIG_HORUS_PROTOCOL) += horus.o\n\nOBJS-$(HAVE_LIBC_MSVCRT)")
    replace(source / "configure", 'http_protocol_select="tcp_protocol"',
            'horus_protocol_deps="openssl"\nhorus_protocol_select="http_protocol https_protocol file_protocol data_protocol"\nhttp_protocol_select="tcp_protocol"')
    replace(source / "libavformat/url.c", '#include "config.h"',
            '#include "config.h"\n#include "config_components.h"')
    replace(source / "libavformat/url.c", '#include "url.h"',
            '#include "url.h"\n#if CONFIG_HORUS_PROTOCOL\n#include "horus.h"\n#endif')
    replace(source / "libavformat/url.c", '    URLComponents ub, uc;\n',
            '    URLComponents ub, uc;\n#if CONFIG_HORUS_PROTOCOL\n'
            '    int horus_ret = ff_horus_resolve(buf, size, base, rel, handle_dos_paths);\n'
            '    if (horus_ret != AVERROR(ENOSYS))\n        return horus_ret;\n#endif\n')
    replace(source / "libavformat/hls.c", '#include "url.h"',
            '#include "url.h"\n#if CONFIG_HORUS_PROTOCOL\n#include "horus.h"\n'
            '#undef MAX_URL_SIZE\n#define MAX_URL_SIZE HORUS_MAX_URI\n#endif')
    replace(source / "libavformat/hls.c", '    ret = ff_http_do_new_request2(uc, url, options);',
            '#if CONFIG_HORUS_PROTOCOL\n    if (!strcmp(uc->prot->name, "horus"))\n'
            '        ret = ff_horus_new_request(uc, url, options);\n    else\n#endif\n'
            '        ret = ff_http_do_new_request2(uc, url, options);')
    replace(source / "libavformat/hls.c", '    } else if (av_strstart(proto_name, "data", NULL)) {',
            '#if CONFIG_HORUS_PROTOCOL\n    } else if (!strcmp(proto_name, "horus")) {\n'
            '        is_http = ff_horus_http(url);\n#endif\n'
            '    } else if (av_strstart(proto_name, "data", NULL)) {')
    replace(source / "libavformat/hls.c", '    int is_http = av_strstart(url, "http", NULL);',
            '    int is_http = av_strstart(url, "http", NULL);\n#if CONFIG_HORUS_PROTOCOL\n'
            '    is_http |= ff_horus_http(url);\n#endif')
    replace(source / "fftools/ffprobe.c", '#include "config.h"',
            '#include "config.h"\n#include "config_components.h"')
    replace(source / "fftools/ffprobe.c", '#include "libavformat/avformat.h"',
            '#include "libavformat/avformat.h"\n#if CONFIG_HORUS_PROTOCOL\n'
            '#include "libavformat/horus.h"\n#endif')
    replace(source / "fftools/ffprobe.c", '    while ((tag = av_dict_iterate(tags, tag))) {',
            '    while ((tag = av_dict_iterate(tags, tag))) {\n#if CONFIG_HORUS_PROTOCOL\n'
            '        /* Source-controlled tags may themselves contain a private URL.\n'
            '         * Keep only validated language metadata for protected inputs. */\n'
            '        if (ff_horus_active() && (strcmp(tag->key, "language") ||\n'
            '            !ff_horus_safe_language(tag->value)))\n            continue;\n#endif')
    for path, text in PENDING.items():
        path.write_text(text, encoding="utf-8")
    for name in ("horus.c", "horus.h"):
        shutil.copyfile(HERE / name, source / "libavformat" / name)
    hashes = {str(p.relative_to(source)): hashlib.sha256(p.read_bytes()).hexdigest()
              for p in [source / "libavformat" / name for name in ("horus.c", "horus.h", "url.c", "hls.c", "protocols.c", "Makefile")]
              + [source / "configure", source / "fftools/ffprobe.c"]}
    marker.write_text(json.dumps({"protocol_version": 1, "patch_files": hashes}, indent=2) + "\n", encoding="utf-8")
    return hashes


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("source")
    print(json.dumps({"patched": True, "files": apply(parser.parse_args().source)}))
