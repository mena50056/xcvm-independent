/* Horus protected source protocol. SPDX-License-Identifier: LGPL-2.1-or-later */
#ifndef AVFORMAT_HORUS_H
#define AVFORMAT_HORUS_H

#define HORUS_MAX_URI 65536
struct URLContext;
struct AVDictionary;
int ff_horus_active(void);
int ff_horus_http(const char *uri);
int ff_horus_new_request(struct URLContext *h, const char *uri,
                         struct AVDictionary **options);
int ff_horus_resolve(char *buf, int size, const char *base, const char *relative,
                     int handle_dos_paths);
int ff_horus_safe_language(const char *value);

#endif
