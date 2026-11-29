#!/usr/bin/env bash
# run-purge-tests.sh - run the purge-http.php harness (the counterpart of fail2ban-test/run-e2e.sh).
#
#   ./run-purge-tests.sh                          mock harness + real-nginx matrix (v4 build)
#   ./run-purge-tests.sh --only mock              mock harness only (php CLI, no nginx): run.php, gen-scan.php,
#                                                 gen-index.php, purged-all-deferred.php, spelling-test.php, traffic-test.php
#   ./run-purge-tests.sh --only matrix [SC ...]   real nginx only, optionally just the named scenarios
#   ./run-purge-tests.sh --build                  build the nginx variant first if it is missing or was built from another
#                                                 ngx_cache_purge ref than the one under test (see below)
#   ./run-purge-tests.sh --ng v30 --only matrix sync ambig     other ngx_cache_purge build (v4 | v30 | v25)
#
# Scenarios (matrix): sync ambig ns none wrongzone single202 legacy_off race_timeout race_invalidated race_invalidated_single
#                     ns_keys ns_index race race_nostatus race_off slowq slowq_marker
#                     v4 error codes / Vary: denied method405 nocache keymismatch wrongep deletefail scanfail vary vary_off badsel
#
# Environment:
#   PLUGIN_FILE  purge-http.php under test
#                (default: the plugin deployed in the Docker stack, else ../includes/purge-http.php)
#   NGROOT       where the nginx builds live (default: ./ng next to this script)
#   NGX_CACHE_PURGE_REF
#                ngx_cache_purge tag/branch to build and test for the selected --ng (default: v4 = 4.0.2,
#                v30 = releases/stable-3.0, v25 = releases/stable-2.5). A build made from another ref is
#                never reused: the runner compares it with $PFX/.module-ref and stops (exit 2) or, with
#                --build, rebuilds.
#   BUILD        build/source cache of build-nginx.sh (default: ./build)
#   DELAY        seconds the delay proxy holds answers in race_timeout (default 3)
#
# The ruleset itself is run.php (mock) and e2e.php (real nginx); this wrapper only wires them.
# Real nginx needs: git build-essential libpcre2-dev zlib1g-dev libssl-dev python3 curl and php-fpm
# (the Docker stack's actionstart-purge.sh installs them inside wordpress-fpm).
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export NGROOT="${NGROOT:-$HERE/ng}"
export BUILD="${BUILD:-$HERE/build}"
export XDEBUG_MODE=off                       # the wordpress image ships xdebug; it only slows the run

DEPLOYED=/var/www/html/wp-content/plugins/fastcgi-cache-purge-and-preload-nginx/includes/purge-http.php
if [ -z "${PLUGIN_FILE:-}" ];                       then
    if   [ -f "$DEPLOYED" ];                        then PLUGIN_FILE="$DEPLOYED"
    elif [ -f "$HERE/../includes/purge-http.php" ]; then PLUGIN_FILE="$HERE/../includes/purge-http.php"
    else echo "purge-http.php not found - set PLUGIN_FILE=/path/to/purge-http.php" >&2; exit 2; fi
fi
PLUGIN_FILE="$(readlink -f "$PLUGIN_FILE")"
[ -f "$PLUGIN_FILE" ] || { echo "PLUGIN_FILE not found: $PLUGIN_FILE" >&2; exit 2; }

ONLY=all; NGV=v4; DO_BUILD=0; SC=()
while [ $# -gt 0 ]; do
    case "$1" in
        --only)  ONLY="${2:?--only mock|matrix}"; shift ;;
        --ng)    NGV="${2:?--ng v4|v30|v25}"; shift ;;
        --build) DO_BUILD=1 ;;
        -h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d;s/^# \{0,1\}//'; exit 0 ;;
        *)       SC+=("$1") ;;
    esac
    shift
done
case "$ONLY" in all|mock|matrix) ;; *) echo "--only must be mock or matrix" >&2; exit 2 ;; esac

case "$NGV" in
    v4)  REF=4.0.2;                  PFX="$NGROOT/nginx-run";    E2E_EXTRA="" ;;   # pinned release tag, not the moving stable-4.0 branch
    v30) REF=releases/stable-3.0;    PFX="$NGROOT/nginx-run303"; E2E_EXTRA="v30" ;;
    v25) REF=releases/stable-2.5;    PFX="$NGROOT/nginx-run256"; E2E_EXTRA="" ;;
    *)   echo "--ng must be v4, v30 or v25" >&2; exit 2 ;;
esac
REF="${NGX_CACHE_PURGE_REF:-$REF}"
# Scenarios other than the v4 ones depend on module features; pick them explicitly for v30 / v25.
[ ${#SC[@]} -eq 0 ] && [ "$NGV" = v30 ] && SC=(sync ambig)
[ ${#SC[@]} -eq 0 ] && [ "$NGV" = v25 ] && SC=(v25)

echo "purge-http.php : $PLUGIN_FILE"
RC=0

if [ "$ONLY" = all ] || [ "$ONLY" = mock ]; then
    echo; echo "== mock harness (run.php)"
    php "$HERE/run.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1   # pipefail: run.php's exit status counts
    echo; echo "== generation-mode scans (gen-scan.php)"
    php "$HERE/gen-scan.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1
    echo; echo "== generation-mode index, FP1 and FP2 (gen-index.php)"
    php "$HERE/gen-index.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1
    echo; echo "== deferred Purge All follow-up"
    php "$HERE/purged-all-deferred.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1
    echo; echo "== multi-spelling keys: %d9 / %D9 / raw UTF-8 (spelling-test.php)"
    php "$HERE/spelling-test.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1
    echo; echo "== traffic hit ratio: sampling, restart epoch, preload exclusion (traffic-test.php)"
    # Loads state.php and dashboard-widget.php from the directory of $PLUGIN_FILE; a lone patched copy of
    # purge-http.php has no siblings, so say so instead of failing the whole run.
    if [ -f "$(dirname "$PLUGIN_FILE")/state.php" ] && [ -f "$(dirname "$PLUGIN_FILE")/dashboard-widget.php" ]; then
        php "$HERE/traffic-test.php" "$PLUGIN_FILE" | tail -n "${MOCK_TAIL:-25}" || RC=1
    else
        echo "NOTE: state.php / dashboard-widget.php not next to $PLUGIN_FILE, traffic tests skipped"
    fi
fi

if [ "$ONLY" = all ] || [ "$ONLY" = matrix ]; then
    echo; echo "== real nginx matrix ($NGV: $PFX)"
    HAVE_REF=""; [ -f "$PFX/.module-ref" ] && HAVE_REF="$(cat "$PFX/.module-ref")"
    BUILD_WHY=""
    if   [ ! -x "$PFX/sbin/nginx" ];            then BUILD_WHY="nginx build missing: $PFX/sbin/nginx"
    elif [ "${HAVE_REF%% *}" != "$REF" ];       then BUILD_WHY="nginx build at $PFX was made from ngx_cache_purge '${HAVE_REF:-unknown (no .module-ref stamp)}', want '$REF'"
    fi
    if [ -n "$BUILD_WHY" ]; then
        if [ "$DO_BUILD" -eq 1 ]; then
            echo "$BUILD_WHY - building"
            "$HERE/build-nginx.sh" "$REF" "$PFX"
        else
            echo "$BUILD_WHY - run with --build (or build-nginx.sh $REF $PFX)" >&2
            exit 2
        fi
    fi
    echo "ngx_cache_purge : $(cat "$PFX/.module-ref")"
    NG="$PFX" E2E_EXTRA="$E2E_EXTRA" "$HERE/matrix.sh" "$PLUGIN_FILE" ${SC[@]+"${SC[@]}"} || RC=1
fi

echo
if [ "$RC" -eq 0 ]; then echo "ALL PURGE-HTTP CHECKS PASSED"; else echo "PURGE-HTTP CHECKS FAILED"; fi
exit "$RC"
