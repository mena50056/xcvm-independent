/*
 * Horus authenticated, node-local input descriptors.
 * SPDX-License-Identifier: LGPL-2.1-or-later
 *
 * This hides source metadata from argv and normal diagnostics. It is not an
 * isolation boundary against root on the host that decrypts the descriptor.
 */
#ifndef _GNU_SOURCE
#define _GNU_SOURCE 1
#endif
#include "config.h"
#include <errno.h>
#include <fcntl.h>
#include <stdatomic.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>
#include <openssl/crypto.h>
#include <openssl/evp.h>
#include <openssl/rand.h>
#include "libavutil/avstring.h"
#include "libavutil/base64.h"
#include "libavutil/intreadwrite.h"
#include "libavutil/log.h"
#include "libavutil/mem.h"
#include "libavutil/opt.h"
#include "avformat.h"
#include "horus.h"
#include "http.h"
#include "url.h"

#define MAX_PLAIN 32768
#define PREFIX "horus://v1/"

typedef struct Descriptor {
    char kid[17];
    char *field[6];
} Descriptor;

typedef struct HorusContext {
    const AVClass *class;
    URLContext *inner;
    char *location;
    char *cookies;
} HorusContext;

static atomic_int protected_input;

int ff_horus_active(void)
{
    return atomic_load_explicit(&protected_input, memory_order_relaxed);
}

int ff_horus_safe_language(const char *s)
{
    size_t i, n = strlen(s);
    if (n != 2 && n != 3)
        return 0;
    for (i = 0; i < n; i++)
        if (s[i] < 'a' || s[i] > 'z')
            return 0;
    return 1;
}

static void quiet(void)
{
    atomic_store_explicit(&protected_input, 1, memory_order_relaxed);
    /* Inner HTTP/HLS errors may contain credentials, even at AV_LOG_ERROR.
     * Detailed libav diagnostics are deliberately unavailable for protected
     * inputs. Progress files and process exit status remain available. */
    av_log_set_level(AV_LOG_QUIET);
    /* FFREPORT/-report installs a callback with a separate verbosity gate.
     * It must not receive decrypted nested-protocol messages either. */
    av_log_set_callback(av_log_default_callback);
}

static void clear_descriptor(Descriptor *d)
{
    int i;
    for (i = 1; i <= 5; i++) {
        if (d->field[i])
            OPENSSL_cleanse(d->field[i], strlen(d->field[i]));
        av_freep(&d->field[i]);
    }
    OPENSSL_cleanse(d->kid, sizeof(d->kid));
}

static int read_key(const char *kid, unsigned char key[32])
{
    const char *directory = getenv("HORUS_SOURCE_KEY_DIR");
    struct stat st;
    unsigned char extra;
    int directory_fd = -1, fd = -1, ret = AVERROR(EACCES);
    size_t done = 0;
    char name[21];
    if (!directory || !*directory)
        directory = "/etc/horus/source-keys";
    if (*directory != '/')
        return ret;
    snprintf(name, sizeof(name), "%s.key", kid);
    directory_fd = open(directory, O_RDONLY | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC);
    if (directory_fd < 0)
        goto end;
    if (fstat(directory_fd, &st) || (st.st_mode & 0077) ||
        (st.st_uid != geteuid() && st.st_uid != 0))
        goto end;
    fd = openat(directory_fd, name, O_RDONLY | O_NOFOLLOW | O_CLOEXEC | O_NONBLOCK);
    if (fd < 0 || fstat(fd, &st) || !S_ISREG(st.st_mode) ||
        (st.st_mode & 0077) || st.st_size != 32 ||
        (st.st_uid != geteuid() && st.st_uid != 0))
        goto end;
    while (done < 32) {
        ssize_t n = read(fd, key + done, 32 - done);
        if (n < 0 && errno == EINTR)
            continue;
        if (n <= 0)
            goto end;
        done += n;
    }
    if (read(fd, &extra, 1) != 0)
        goto end;
    ret = 0;
end:
    if (fd >= 0)
        close(fd);
    if (directory_fd >= 0)
        close(directory_fd);
    if (ret < 0)
        OPENSSL_cleanse(key, 32);
    return ret;
}

static char *encode(const unsigned char *bytes, int length)
{
    char *result = av_malloc(AV_BASE64_SIZE(length));
    char *p;
    if (!result)
        return NULL;
    av_base64_encode(result, AV_BASE64_SIZE(length), bytes, length);
    for (p = result; *p; p++) {
        if (*p == '+') *p = '-';
        else if (*p == '/') *p = '_';
        else if (*p == '=') { *p = 0; break; }
    }
    return result;
}

static int parse_uri(const char *uri, char kid[17], unsigned char **bytes)
{
    const char *p, *slash;
    char *token = NULL, *canonical = NULL;
    int n, length, i, ret = AVERROR_INVALIDDATA;
    *bytes = NULL;
    if (strlen(uri) >= HORUS_MAX_URI || !av_strstart(uri, PREFIX, &p) || strlen(p) < 25)
        return ret;
    for (i = 0; i < 16; i++) {
        if (!((p[i] >= '0' && p[i] <= '9') || (p[i] >= 'a' && p[i] <= 'f')))
            return ret;
        kid[i] = p[i];
    }
    kid[16] = 0;
    if (p[16] != '/')
        return ret;
    p += 17;
    slash = strchr(p, '/');
    if (!slash || slash == p || strchr(slash + 1, '/') ||
        strncmp(slash + 1, "source.", 7) || strlen(slash + 8) > 12 || !slash[8])
        return ret;
    for (i = 8; slash[i]; i++)
        if (!((slash[i] >= 'a' && slash[i] <= 'z') || (slash[i] >= '0' && slash[i] <= '9')))
            return ret;
    length = slash - p;
    if (length % 4 == 1 || length > AV_BASE64_SIZE(MAX_PLAIN + 28))
        return ret;
    token = av_malloc(length + 1);
    *bytes = av_malloc(MAX_PLAIN + 29);
    if (!token || !*bytes) { ret = AVERROR(ENOMEM); goto end; }
    for (i = 0; i < length; i++) {
        unsigned char ch = p[i];
        if (!((ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') ||
              (ch >= '0' && ch <= '9') || ch == '-' || ch == '_'))
            goto end;
        token[i] = ch == '-' ? '+' : ch == '_' ? '/' : ch;
    }
    token[length] = 0;
    n = av_base64_decode(*bytes, token, MAX_PLAIN + 28);
    if (n < 33 || n > MAX_PLAIN + 28)
        goto end;
    canonical = encode(*bytes, n);
    if (!canonical) { ret = AVERROR(ENOMEM); goto end; }
    if (strlen(canonical) != length || memcmp(canonical, p, length))
        goto end;
    ret = n;
end:
    av_free(token);
    av_free(canonical);
    if (ret < 0)
        av_freep(bytes);
    return ret;
}

static int allowed(const char *url)
{
    return av_strstart(url, "http://", NULL) || av_strstart(url, "https://", NULL) ||
           av_strstart(url, "file:", NULL) || av_strstart(url, "data:", NULL) ||
           url[0] == '/';
}

static int allowed_child(const char *base, const char *target)
{
    int base_file = av_strstart(base, "file:", NULL) || base[0] == '/';
    int target_file = av_strstart(target, "file:", NULL) || target[0] == '/';
    return allowed(target) && (base_file || !target_file);
}

static int unpack(const unsigned char *plain, int length, Descriptor *d)
{
    int offset = 4, i;
    if (length < 10 || memcmp(plain, "HRS1", 4))
        return AVERROR_INVALIDDATA;
    while (offset < length) {
        unsigned tag;
        uint32_t n;
        if (length - offset < 5)
            return AVERROR_INVALIDDATA;
        tag = plain[offset++];
        n = AV_RB32(plain + offset);
        offset += 4;
        if (tag < 1 || tag > 5 || d->field[tag] || n > length - offset ||
            (tag == 1 && !n) || memchr(plain + offset, 0, n))
            return AVERROR_INVALIDDATA;
        for (i = 0; i < n; i++) {
            unsigned ch = plain[offset + i];
            if ((ch < 32 || ch == 127) && !((tag == 2 || tag == 4) &&
                (ch == '\r' || ch == '\n' || ch == '\t')))
                return AVERROR_INVALIDDATA;
        }
        d->field[tag] = av_strndup((const char *)plain + offset, n);
        if (!d->field[tag])
            return AVERROR(ENOMEM);
        offset += n;
    }
    if (d->field[5] && *d->field[5]) {
        char hostname[1024];
        int port;
        if (!av_strstart(d->field[5], "http://", NULL))
            return AVERROR_INVALIDDATA;
        av_url_split(NULL, 0, NULL, 0, hostname, sizeof(hostname), &port, NULL, 0, d->field[5]);
        if (!*hostname || (port != -1 && (port < 1 || port > 65535)))
            return AVERROR_INVALIDDATA;
    }
    return d->field[1] && allowed(d->field[1]) ? 0 : AVERROR_INVALIDDATA;
}

static int unseal(const char *uri, Descriptor *d)
{
    unsigned char *bytes = NULL, *plain = NULL, key[32] = {0};
    EVP_CIPHER_CTX *ctx = NULL;
    char aad[26];
    int n, written = 0, tail = 0, ret;
    quiet();
    n = parse_uri(uri, d->kid, &bytes);
    if (n < 0) return n;
    ret = read_key(d->kid, key);
    if (ret < 0) goto end;
    plain = av_mallocz(n);
    ctx = EVP_CIPHER_CTX_new();
    if (!plain || !ctx) { ret = AVERROR(ENOMEM); goto end; }
    snprintf(aad, sizeof(aad), "horus:v1:%s", d->kid);
    ret = AVERROR_INVALIDDATA;
    if (EVP_DecryptInit_ex(ctx, EVP_aes_256_gcm(), NULL, NULL, NULL) != 1 ||
        EVP_CIPHER_CTX_ctrl(ctx, EVP_CTRL_GCM_SET_IVLEN, 12, NULL) != 1 ||
        EVP_DecryptInit_ex(ctx, NULL, NULL, key, bytes) != 1 ||
        EVP_DecryptUpdate(ctx, NULL, &tail, (unsigned char *)aad, strlen(aad)) != 1 ||
        EVP_DecryptUpdate(ctx, plain, &written, bytes + 12, n - 28) != 1 ||
        EVP_CIPHER_CTX_ctrl(ctx, EVP_CTRL_GCM_SET_TAG, 16, bytes + n - 16) != 1 ||
        EVP_DecryptFinal_ex(ctx, plain + written, &tail) != 1)
        goto end;
    ret = unpack(plain, written + tail, d);
end:
    OPENSSL_cleanse(key, sizeof(key));
    if (plain) OPENSSL_cleanse(plain, n);
    av_free(plain);
    av_free(bytes);
    EVP_CIPHER_CTX_free(ctx);
    if (ret < 0) clear_descriptor(d);
    return ret;
}

static const char *extension(const char *url, char output[13])
{
    const char *end = url + strcspn(url, "?#"), *dot = NULL, *p;
    size_t n;
    for (p = url; p < end; p++) {
        if (*p == '/') dot = NULL;
        else if (*p == '.') dot = p + 1;
    }
    n = dot ? end - dot : 0;
    if (!n || n > 12) return "ts";
    for (p = dot; p < end; p++)
        if (!((*p >= 'a' && *p <= 'z') || (*p >= 'A' && *p <= 'Z') ||
              (*p >= '0' && *p <= '9')))
            return "ts";
    for (p = dot; p < end; p++) output[p - dot] = av_tolower(*p);
    output[n] = 0;
    return output;
}

static int seal(char *output, int size, const Descriptor *d)
{
    unsigned char *plain = NULL, *bytes = NULL, key[32] = {0};
    EVP_CIPHER_CTX *ctx = NULL;
    char *encoded = NULL, aad[26], ext[13];
    int i, length = 4, offset = 4, written = 0, tail = 0, ret = AVERROR_INVALIDDATA;
    for (i = 1; i <= 5; i++) {
        size_t n = d->field[i] ? strlen(d->field[i]) : 0;
        if (n > MAX_PLAIN || length + n + 5 > MAX_PLAIN)
            goto end;
        if (d->field[i]) length += n + 5;
    }
    if (read_key(d->kid, key) < 0) goto end;
    plain = av_malloc(length);
    bytes = av_malloc(length + 28);
    ctx = EVP_CIPHER_CTX_new();
    if (!plain || !bytes || !ctx) { ret = AVERROR(ENOMEM); goto end; }
    memcpy(plain, "HRS1", 4);
    for (i = 1; i <= 5; i++) if (d->field[i]) {
        int n = strlen(d->field[i]);
        plain[offset++] = i;
        AV_WB32(plain + offset, n);
        offset += 4;
        memcpy(plain + offset, d->field[i], n);
        offset += n;
    }
    snprintf(aad, sizeof(aad), "horus:v1:%s", d->kid);
    if (RAND_bytes(bytes, 12) != 1 ||
        EVP_EncryptInit_ex(ctx, EVP_aes_256_gcm(), NULL, NULL, NULL) != 1 ||
        EVP_CIPHER_CTX_ctrl(ctx, EVP_CTRL_GCM_SET_IVLEN, 12, NULL) != 1 ||
        EVP_EncryptInit_ex(ctx, NULL, NULL, key, bytes) != 1 ||
        EVP_EncryptUpdate(ctx, NULL, &tail, (unsigned char *)aad, strlen(aad)) != 1 ||
        EVP_EncryptUpdate(ctx, bytes + 12, &written, plain, length) != 1 ||
        EVP_EncryptFinal_ex(ctx, bytes + 12 + written, &tail) != 1 ||
        EVP_CIPHER_CTX_ctrl(ctx, EVP_CTRL_GCM_GET_TAG, 16, bytes + 12 + written + tail) != 1)
        goto end;
    encoded = encode(bytes, written + tail + 28);
    if (!encoded) { ret = AVERROR(ENOMEM); goto end; }
    ret = snprintf(output, size, PREFIX "%s/%s/source.%s", d->kid, encoded,
                   extension(d->field[1], ext));
    if (ret >= size || ret >= HORUS_MAX_URI) ret = AVERROR(ENOSPC);
    else ret = 0;
end:
    OPENSSL_cleanse(key, sizeof(key));
    if (plain) OPENSSL_cleanse(plain, length);
    av_free(plain);
    av_free(bytes);
    av_free(encoded);
    EVP_CIPHER_CTX_free(ctx);
    if (ret < 0 && size > 0) output[0] = 0;
    return ret;
}

int ff_horus_resolve(char *buf, int size, const char *base, const char *relative,
                     int handle_dos_paths)
{
    Descriptor d = {0};
    char *absolute = NULL;
    int ret;
    if (!base || !av_strstart(base, "horus:", NULL))
        return AVERROR(ENOSYS);
    quiet();
    if (size <= 0) return AVERROR(ENOSPC);
    ret = unseal(base, &d);
    if (ret < 0) goto end;
    if (av_strstart(relative, "horus:", NULL)) {
        Descriptor child = {0};
        ret = unseal(relative, &child);
        if (ret >= 0 && !allowed_child(d.field[1], child.field[1])) ret = AVERROR(EACCES);
        if (ret >= 0 && av_strlcpy(buf, relative, size) >= size) ret = AVERROR(ENOSPC);
        clear_descriptor(&child);
        goto end;
    }
    absolute = av_malloc(HORUS_MAX_URI);
    if (!absolute) { ret = AVERROR(ENOMEM); goto end; }
    ret = ff_make_absolute_url2(absolute, HORUS_MAX_URI, d.field[1], relative, handle_dos_paths);
    if (ret < 0 || !allowed(absolute)) { ret = AVERROR_INVALIDDATA; goto end; }
    /* An HTTP playlist may not turn the protected reader into a local-file
     * reader. Preserve the existing network/local trust boundary. */
    if (!allowed_child(d.field[1], absolute)) {
        ret = AVERROR(EACCES); goto end;
    }
    OPENSSL_cleanse(d.field[1], strlen(d.field[1]));
    av_free(d.field[1]);
    d.field[1] = absolute;
    absolute = NULL;
    ret = seal(buf, size, &d);
end:
    av_free(absolute);
    clear_descriptor(&d);
    if (ret < 0) buf[0] = 0;
    return ret;
}

static int horus_open(URLContext *h, const char *uri, int flags, AVDictionary **options)
{
    HorusContext *c = h->priv_data;
    Descriptor d = {0};
    AVDictionary *inner_options = NULL;
    uint8_t *location = NULL;
    static const char *names[] = {NULL, NULL, "headers", "user_agent", "cookies", "http_proxy"};
    int i, ret;
    quiet();
    if ((flags & AVIO_FLAG_WRITE) || !(flags & AVIO_FLAG_READ))
        return AVERROR(EACCES);
    ret = unseal(uri, &d);
    if (ret < 0) goto fail;
    if (options) av_dict_copy(&inner_options, *options, 0);
    if (c->cookies && *c->cookies) av_dict_set(&inner_options, "cookies", c->cookies, 0);
    for (i = 2; i <= 5; i++) if (d.field[i] &&
        (i != 4 || !av_dict_get(inner_options, "cookies", NULL, 0)))
        av_dict_set(&inner_options, names[i], d.field[i], 0);
    ret = ffurl_open_whitelist(&c->inner, d.field[1], flags, &h->interrupt_callback,
                              &inner_options, h->protocol_whitelist,
                              h->protocol_blacklist, h);
    /* Return only unconsumed caller options. Descriptor secrets never escape
     * via the caller's unrecognized-options diagnostics. */
    for (i = 2; i <= 5; i++) av_dict_set(&inner_options, names[i], NULL, 0);
    if (options) { av_dict_free(options); *options = inner_options; inner_options = NULL; }
    av_dict_free(&inner_options);
    if (ret < 0) goto fail;
    h->is_streamed = c->inner->is_streamed;
    h->max_packet_size = c->inner->max_packet_size;
    h->rw_timeout = c->inner->rw_timeout;
    c->location = av_malloc(HORUS_MAX_URI);
    if (!c->location) { ret = AVERROR(ENOMEM); goto fail; }
    av_freep(&c->cookies);
    av_opt_get(c->inner, "cookies", AV_OPT_SEARCH_CHILDREN, (uint8_t **)&c->cookies);
    if (c->cookies && *c->cookies) {
        if (d.field[4]) { OPENSSL_cleanse(d.field[4], strlen(d.field[4])); av_freep(&d.field[4]); }
        d.field[4] = av_strdup(c->cookies);
        if (!d.field[4]) { ret = AVERROR(ENOMEM); goto fail; }
    }
    if (av_opt_get(c->inner, "location", AV_OPT_SEARCH_CHILDREN, &location) >= 0 &&
        location && *location) {
        if (!allowed_child(d.field[1], (const char *)location)) { ret = AVERROR_INVALIDDATA; goto fail; }
        OPENSSL_cleanse(d.field[1], strlen(d.field[1]));
        av_free(d.field[1]);
        d.field[1] = (char *)location;
        location = NULL;
        ret = seal(c->location, HORUS_MAX_URI, &d);
    } else {
        av_strlcpy(c->location, uri, HORUS_MAX_URI);
        ret = 0;
    }
    if (ret < 0) goto fail;
    clear_descriptor(&d);
    return 0;
fail:
    av_free(location);
    av_dict_free(&inner_options);
    clear_descriptor(&d);
    if (c->inner) ffurl_closep(&c->inner);
    av_freep(&c->location);
    av_freep(&c->cookies);
    /* Constant message, no source/key/path/HTTP response fragments. */
    fputs("horus: protected source could not be opened\n", stderr);
    return ret;
}

static int horus_read(URLContext *h, unsigned char *buf, int size)
{
    HorusContext *c = h->priv_data;
    return ffurl_read(c->inner, buf, size);
}

int ff_horus_http(const char *uri)
{
    Descriptor d = {0};
    int result = 0;
    if (av_strstart(uri, PREFIX, NULL) && unseal(uri, &d) >= 0)
        result = av_strstart(d.field[1], "http://", NULL) || av_strstart(d.field[1], "https://", NULL);
    clear_descriptor(&d);
    return result;
}

int ff_horus_new_request(URLContext *h, const char *uri, AVDictionary **options)
{
    HorusContext *c = h->priv_data;
    Descriptor d = {0};
    AVDictionary *inner_options = NULL;
    uint8_t *location = NULL;
    static const char *names[] = {NULL, NULL, "headers", "user_agent", "cookies", "http_proxy"};
    int i, ret;
    quiet();
    ret = unseal(uri, &d);
    if (ret < 0) goto end;
    if (strcmp(c->inner->prot->name, "http") && strcmp(c->inner->prot->name, "https")) {
        ret = AVERROR(ENOSYS); goto end;
    }
    if (!av_strstart(d.field[1], "http://", NULL) && !av_strstart(d.field[1], "https://", NULL)) {
        ret = AVERROR(ENOSYS); goto end;
    }
    if (options) av_dict_copy(&inner_options, *options, 0);
    for (i = 2; i <= 5; i++) if (d.field[i] &&
        (i != 4 || !av_dict_get(inner_options, "cookies", NULL, 0)))
        av_dict_set(&inner_options, names[i], d.field[i], 0);
    ret = ff_http_do_new_request2(c->inner, d.field[1], &inner_options);
    for (i = 2; i <= 5; i++) av_dict_set(&inner_options, names[i], NULL, 0);
    if (options) { av_dict_free(options); *options = inner_options; inner_options = NULL; }
    if (ret < 0) goto end;
    av_freep(&c->cookies);
    av_opt_get(c->inner, "cookies", AV_OPT_SEARCH_CHILDREN, (uint8_t **)&c->cookies);
    if (c->cookies && *c->cookies) {
        if (d.field[4]) { OPENSSL_cleanse(d.field[4], strlen(d.field[4])); av_freep(&d.field[4]); }
        d.field[4] = av_strdup(c->cookies);
        if (!d.field[4]) { ret = AVERROR(ENOMEM); goto end; }
    }
    if (av_opt_get(c->inner, "location", AV_OPT_SEARCH_CHILDREN, &location) >= 0 && location && *location) {
        if (!allowed_child(d.field[1], (const char *)location)) { ret = AVERROR_INVALIDDATA; goto end; }
        OPENSSL_cleanse(d.field[1], strlen(d.field[1]));
        av_free(d.field[1]); d.field[1] = (char *)location; location = NULL;
    }
    ret = seal(c->location, HORUS_MAX_URI, &d);
end:
    av_free(location);
    av_dict_free(&inner_options);
    clear_descriptor(&d);
    return ret;
}

static int64_t horus_seek(URLContext *h, int64_t offset, int whence)
{
    HorusContext *c = h->priv_data;
    return ffurl_seek(c->inner, offset, whence);
}

static int horus_close(URLContext *h)
{
    HorusContext *c = h->priv_data;
    ffurl_closep(&c->inner);
    av_freep(&c->location);
    if (c->cookies) OPENSSL_cleanse(c->cookies, strlen(c->cookies));
    av_freep(&c->cookies);
    return 0;
}

static int horus_handle(URLContext *h)
{
    HorusContext *c = h->priv_data;
    return ffurl_get_file_handle(c->inner);
}

#define OFFSET(x) offsetof(HorusContext, x)
static const AVOption horus_options[] = {
    {"location", "Opaque final source location", OFFSET(location), AV_OPT_TYPE_STRING,
     { .str = NULL }, 0, 0, AV_OPT_FLAG_DECODING_PARAM | AV_OPT_FLAG_EXPORT | AV_OPT_FLAG_READONLY},
    {"cookies", "Private in-memory HTTP cookie state", OFFSET(cookies), AV_OPT_TYPE_STRING,
     { .str = NULL }, 0, 0, AV_OPT_FLAG_DECODING_PARAM | AV_OPT_FLAG_EXPORT},
    {NULL}
};
static const AVClass horus_class = {
    .class_name = "horus",
    .item_name = av_default_item_name,
    .option = horus_options,
    .version = LIBAVUTIL_VERSION_INT,
};

const URLProtocol ff_horus_protocol = {
    .name = "horus",
    .url_open2 = horus_open,
    .url_read = horus_read,
    .url_seek = horus_seek,
    .url_close = horus_close,
    .url_get_file_handle = horus_handle,
    .priv_data_size = sizeof(HorusContext),
    .priv_data_class = &horus_class,
    .flags = URL_PROTOCOL_FLAG_NETWORK,
    .default_whitelist = "file,http,https,tcp,tls,data,crypto,horus",
};
