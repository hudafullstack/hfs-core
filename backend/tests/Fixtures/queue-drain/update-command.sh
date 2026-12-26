#!/bin/bash
# Fixture ONLY: every privileged/network/source-changing command is intercepted.
# No fallback to a real git/sudo/systemctl/php/composer/node/npm/curl/rm is allowed.
name="${0##*/}"
printf '%s %s\n' "$name" "$*" >> "$FLOW_ROOT/commands.log"
case "$name" in
  sudo)
    if [ "${1:-}" = -u ]; then shift 2; fi
    if [ "${1:-}" = -H ]; then shift; fi
    case "${1:-}" in
      git|systemctl|composer|env|test|"$FLOW_ROOT/bin/php") "$@" ;;
      *) exit 99 ;;
    esac
    ;;
  git)
    case "$*" in
      *--is-shallow-repository*) echo false ;;
      *'merge-base --is-ancestor'*) exit 0 ;;
      *'symbolic-ref --quiet --short'*) echo fixture-branch ;;
      *'rev-parse'*'^{commit}'*) printf '%040d\n' 2 ;;
      *'rev-parse'*) printf 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\n' ;;
    esac
    ;;
  php)
    case "$*" in
      *panel:queue-worker*) [ "$FLOW_FAIL" != configure ] ;;
      *panel:backup-database*)
        if [ ! -f "$FLOW_ROOT/job-completed" ]; then echo snapshot-before-drain >> "$FLOW_ROOT/commands.log"; fi
        : > "$FLOW_ROOT/backup.sqlite"; echo "$FLOW_ROOT/backup.sqlite" ;;
      *'-restore.php'*) echo restore-called >> "$FLOW_ROOT/commands.log"; exit 10 ;;
      *'artisan migrate '*) [ "$FLOW_FAIL" != migrate ] ;;
      *) exit 0 ;;
    esac
    ;;
  systemctl)
    case "$*" in *'show -p MainPID'*) echo 4242; exit 0 ;; esac
    if [ "${1:-}" = restart ] && [ "${2:-}" = fixture-queue.service ] && [ "$FLOW_FAIL" = resume ]; then
      echo completed-post-resume-job >> "$FLOW_ROOT/commands.log"
      exit 1
    fi
    if [ "$*" = 'restart fixture-fpm.service' ] && [[ "$FLOW_FAIL" = fpm* ]]; then
      echo 'Job for fixture-fpm.service failed because the control process exited with error code.' >&2
      : > "$FLOW_ROOT/fpm-failed"
      exit 1
    fi
    if [ "${1:-}" = stop ] && [ "$FLOW_FAIL" = fpm-and-queue ] && [ -f "$FLOW_ROOT/fpm-failed" ]; then exit 1; fi
    if [ "${1:-}" = stop ]; then
      [ "$FLOW_FAIL" != stop ] || exit 1
      if [ ! -f "$FLOW_ROOT/job-completed" ]; then
        echo completed-current-job >> "$FLOW_ROOT/commands.log"
        : > "$FLOW_ROOT/job-completed"
      fi
    fi
    ;;
  curl)
    [ "$FLOW_FAIL" != health ] || exit 7
    # The interface on its own port, where there is no certificate.
    if [[ "$*" == *'http://127.0.0.1:'* ]]; then echo 204; exit 0; fi
    if [ "$FLOW_FAIL" = certificate ] && [[ " $* " != *' --insecure '* ]]; then
      echo 'curl: (60) SSL certificate problem: self-signed certificate' >&2
      exit 60
    fi
    case "$*" in
      *'%{http_code}'*) echo 200 ;;
      *) echo '{"version":"1.0.2"}' ;;
    esac
    ;;
  ss) echo 'LISTEN 0 511 127.0.0.1:3100 0.0.0.0:* users:(("node",pid=4242,fd=20))' ;;
  composer|node|npm|chown|rm|ln|mv|tar|sleep) exit 0 ;;
  *) exit 99 ;;
esac
