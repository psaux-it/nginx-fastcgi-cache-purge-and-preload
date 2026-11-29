#!/bin/bash
# usage: stop-8081.sh [port]   (default 8081, the port every harness nginx binds)
# Stops whatever nginx holds the harness port, whichever prefix / NGROOT / build it was started from
# (a build of another ngx_cache_purge ref, benchmark/bench.py's pb-nginx, a crashed earlier run).
# The pid files nginx.sh used to check only cover the three builds under the *current* NGROOT, so a leftover
# nginx from another NGROOT kept the port, the new nginx could not bind and e2e.php then talked to the OLD
# server: a FAIL that says nothing about the plugin.
# Needs only /proc (no ss / lsof / fuser: the wordpress-fpm image of the Docker stack has none of them) and root.
# Only processes named "nginx" are stopped. Anything else on the port is reported and left alone.
# Exit: 0 port free (or freed) | 1 port busy (non-nginx owner, or still busy after 10 s) | 2 cannot tell (no /proc/net/tcp)
# NPP_KEEP_FOREIGN_8081=1 turns the sweep off (use it on a host where 8081 belongs to a real nginx).
PORT=${1:-8081}
[ "${NPP_KEEP_FOREIGN_8081:-0}" = 1 ] && exit 0
[ -r /proc/net/tcp ] || { echo "stop-8081.sh: no /proc/net/tcp, cannot look for a listener on :$PORT" >&2; exit 2; }

inodes() {      # socket inodes in LISTEN state on :$PORT (any address, IPv4 and IPv6)
  awk -v p=":$(printf '%04X' "$PORT")" 'FNR > 1 && $4 == "0A" && $2 ~ p "$" { print $10 }' /proc/net/tcp /proc/net/tcp6 2>/dev/null | sort -u
}

listeners() {   # pids holding such a socket
  local ino f
  for ino in $(inodes); do
    for f in $(find /proc/[0-9]*/fd -maxdepth 1 -lname "socket:\\[$ino\\]" 2>/dev/null); do
      f=${f#/proc/}; echo "${f%%/*}"
    done
  done | sort -u
}

# A root without CAP_SYS_PTRACE (Docker default) cannot read /proc/<pid>/fd of other users' processes, e.g. nginx workers running
# as nobody. The master (root) is normally readable and found above; this is the fallback for an orphaned worker whose master died.
unreadable_nginx() {
  local d
  for d in /proc/[0-9]*; do
    [ "$(cat "$d/comm" 2>/dev/null)" = nginx ] && ! ls -l "$d/fd" >/dev/null 2>&1 && echo "${d#/proc/}"
  done
}

alive() { [ -r "/proc/$1/status" ] && ! grep -q '^State:[[:space:]]*Z' "/proc/$1/status" 2>/dev/null; }   # a zombie is gone

gone() {   # wait until every pid we signalled has really exited (a master still shutting down would delete the new master's pid file)
  local p j
  for j in $(seq 1 50); do
    for p in $stopped; do alive "$p" && continue 2; done
    return 0
  done
  for p in $stopped; do kill -9 "$p" 2>/dev/null; done; sleep 0.2
}

stopped=""
for i in $(seq 1 50); do                      # ~10 s
  pids=$(listeners)
  if [ -z "$pids" ]; then
    [ -z "$(inodes)" ] && { gone; exit 0; }
    pids=$(unreadable_nginx)
    [ -z "$pids" ] && { echo "stop-8081.sh: :$PORT is listening but its owner cannot be identified (run as root)" >&2; exit 1; }
  fi
  ng=""; other=""
  for p in $pids; do
    if [ "$(cat /proc/$p/comm 2>/dev/null)" = nginx ]; then ng="$ng $p"; else other="$other $p($(cat /proc/$p/comm 2>/dev/null))"; fi
  done
  if [ -n "$other" ]; then echo "stop-8081.sh: :$PORT is held by a non-nginx process:$other - not touching it" >&2; exit 1; fi
  [ "$i" -eq 1 ] && echo "stop-8081.sh: stopping nginx on :$PORT (pid$ng)" >&2
  stopped="$stopped $ng"
  if [ "$i" -le 25 ]; then kill $ng 2>/dev/null; else kill -9 $ng 2>/dev/null; fi   # TERM first, KILL after ~5 s
  sleep 0.2
done
echo "stop-8081.sh: :$PORT is still busy after 10 s" >&2; exit 1
