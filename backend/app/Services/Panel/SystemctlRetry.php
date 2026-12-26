<?php

namespace App\Services\Panel;

/**
 * `systemctl` for the self-updaters, asked again while systemd does not answer.
 *
 * Ubuntu's automatic updates replace systemd or a library it uses at any time of the day. For a
 * moment every systemctl then fails ("disconnected from message bus" and the like) although nothing is
 * wrong, and an update that had only the restart of its services left went back. install.sh has the same
 * guard (run_systemctl). A test keeps the answers both ask again for equal.
 */
class SystemctlRetry
{
    /** Tries in all, five seconds apart, as in install.sh. */
    public const TRIES = 6;

    /**
     * Bash: `ask_systemctl restart unit`. Any other failure is one at the first try, so a unit that does
     * not start is never started six times.
     */
    public const GUARD = <<<'BASH'
ask_systemctl() {
    local attempt output
    for attempt in 1 2 3 4 5 6; do
        if output="$(sudo systemctl "$@" 2>&1)"; then
            return 0
        fi
        echo "$output"
        case "${output,,}" in
            *"disconnected from message bus"* \
            | *"failed to connect to bus"* \
            | *"scope bus via local transport"* \
            | *"transport endpoint is not connected"* \
            | *"connection reset by peer"* \
            | *"d-bus connection terminated"*) ;;
            *) return 1 ;;
        esac
        [ "$attempt" = 6 ] || sleep 5
    done
    return 1
}
BASH;
}
