#!/bin/bash
# usage: build-nginx.sh <ngx_cache_purge ref> <install prefix>
#   build-nginx.sh 4.0.2 $NGROOT/nginx-run                    (v4, pinned release tag; needs --with-threads)
#   build-nginx.sh releases/stable-3.0 $NGROOT/nginx-run303   (v3.0)
#   build-nginx.sh releases/stable-2.5 $NGROOT/nginx-run256   (v2.5)
# <ref> is any tag or branch of nginx-modules/ngx_cache_purge. The module checkout is refreshed to <ref> on every
# run, so a cached clone of an older release (or of a moving branch) is never built by accident.
# After a successful build the prefix holds two stamps that the test runner and the benchmarks read:
#   $PFX/.module-ref   "<ref> <short commit>"
#   $PFX/.module-src   path of the module checkout the binary was built from
# NGROOT (default ./ng next to this script) only moves the default build dir; BUILD overrides it.
# Needs: git build-essential libpcre2-dev zlib1g-dev libssl-dev
set -e
HERE=$(cd "$(dirname "$0")" && pwd)
REF=${1:?usage: build-nginx.sh <ngx_cache_purge ref> <install prefix>}; PFX=${2:?usage: build-nginx.sh <ngx_cache_purge ref> <install prefix>}
TAG=${REF//\//_}; NGROOT=${NGROOT:-$HERE/ng}; B=${BUILD:-$NGROOT/build}
# The script changes directory below, so a relative prefix (as in "build-nginx.sh 4.0.2 http-purge-test/ng/nginx-run") would be
# baked into nginx relative to nginx-src/ and installed there, not where the runner and the benchmarks look for it.
abspath() { mkdir -p "$1" && (cd "$1" && pwd); }
B=$(abspath "$B"); PFX=$(abspath "$PFX")
MOD=$B/mod-$TAG
trap 'echo "build-nginx.sh: FAILED (ref $REF); logs: $B/conf-$TAG.log $B/make-$TAG.log" >&2' ERR
cd "$B"
[ -d nginx-src ] || git -c advice.detachedHead=false clone -q --depth 1 --branch release-1.31.6 https://github.com/nginx/nginx.git nginx-src
if [ -d "$MOD/.git" ]; then
    git -C "$MOD" fetch -q --depth 1 origin "$REF" && git -C "$MOD" -c advice.detachedHead=false checkout -q --force FETCH_HEAD \
        || echo "WARN: cannot refresh $MOD from origin, building the existing checkout ($(git -C "$MOD" rev-parse --short HEAD))" >&2
else
    git -c advice.detachedHead=false clone -q --depth 1 --branch "$REF" https://github.com/nginx-modules/ngx_cache_purge.git "$MOD"
fi
COMMIT=$(git -C "$MOD" rev-parse --short HEAD)
# the v4 line (background queue, thread pool) is the one that has ngx_cache_purge_queue.c; v2.5 / v3.0 do not
THREADS=""; [ -f "$MOD/ngx_cache_purge_queue.c" ] && THREADS="--with-threads"
cd nginx-src
# a stamp must never outlive the binary it describes: drop it now, write it again only after a complete install
rm -f "$PFX/.module-ref" "$PFX/.module-src"
make clean >/dev/null 2>&1 || true
./auto/configure --prefix="$PFX" $THREADS --add-module="$MOD" > ../conf-$TAG.log 2>&1
make -j"$(nproc)" > ../make-$TAG.log 2>&1
make install > /dev/null 2>&1
echo "$REF $COMMIT" > "$PFX/.module-ref"
echo "$MOD" > "$PFX/.module-src"
echo "DONE $REF $COMMIT"
