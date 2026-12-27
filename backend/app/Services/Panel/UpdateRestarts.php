<?php

namespace App\Services\Panel;

/**
 * Apply Ubuntu's library updates to PHP-FPM and the web server once, gently, instead of after
 * every package.
 *
 * unattended-upgrades installs one package at a time and needrestart restarts every service still
 * using an old library after each one: on a fresh server panel-fpm restarted 20 times in about five
 * minutes, and each restart is a moment of 502s for the panel and
 * the sites. Now needrestart leaves PHP-FPM and the web server alone, and an apt hook starts one
 * run of the refresh script, which waits until apt has gone quiet: PHP-FPM is reloaded (USR2 starts
 * a new master on the new libraries and keeps its socket open, so nothing is refused), a web server
 * still on an old library is restarted once. A failed reload falls back to a restart, so a library
 * fix is never left out.
 *
 * The database servers and Redis follow the same way: every restart cuts the sites' connections and
 * breaks an installer or a restore that is running. They are restarted once, while the queue worker
 * has no job and starts none ({@see WorkerLock}), however long that takes. What could not be done is
 * tried again every ten minutes, and never forgotten. An update of the database's own package still restarts
 * it at once: its package script does that, not needrestart.
 *
 * install.sh writes the same files (`keep_web_from_needrestart`, `install_apply_updates`);
 * `panel:update-restarts` writes them on servers installed before, and a test keeps both in step.
 */
class UpdateRestarts
{
    public static function needrestartConfPath(string $slug): string
    {
        return "/etc/needrestart/conf.d/{$slug}-web.conf";
    }

    public static function scriptPath(string $slug): string
    {
        return "/usr/local/sbin/{$slug}-apply-updates";
    }

    public static function unitPath(string $slug): string
    {
        return "/etc/systemd/system/{$slug}-apply-updates.service";
    }

    public static function timerPath(string $slug): string
    {
        return "/etc/systemd/system/{$slug}-apply-updates.timer";
    }

    /** What the hook leaves for the script: there while a refresh is still owed. Gone after a reboot, like the old libraries. */
    public static function pendingPath(string $slug): string
    {
        return "/run/{$slug}-apply-updates.pending";
    }

    public static function aptHookPath(string $slug): string
    {
        return "/etc/apt/apt.conf.d/99{$slug}-apply-updates";
    }

    public static function needrestartConf(string $slug): string
    {
        return <<<CONF
            # Managed by the control panel. needrestart leaves PHP-FPM, the web server, the database servers and
            # Redis alone after each package; /usr/local/sbin/{$slug}-apply-updates refreshes them once, when apt
            # is done.
            \$nrconf{override_rc}{qr(^\\Q{$slug}-fpm.service\\E\$)} = 0;
            \$nrconf{override_rc}{qr(^php[0-9.]+-fpm\\.service\$)} = 0;
            \$nrconf{override_rc}{qr(^(nginx|apache2|lshttpd)\\.service\$)} = 0;
            # Not for a unit you have a rule of your own for: yours stays valid. '' (not 0) marks the panel's
            # rule: the script restarts what has it, and leaves alone what your own 0 excludes.
            {
                my \$own = join '|', map { "(?:\$_)" } keys %{\$nrconf{override_rc}};
                \$own = "(?!.*(?:\${own}))" if length \$own;
                \$nrconf{override_rc}{qr(^\${own}(?:mysql|mariadb|mongod|redis-server|postgresql\\@.+)\\.service\$)} = '';
            }
            # Never the helper itself: it waits for apt to finish, so a synchronous restart from inside apt
            # would make each wait for the other (dpkg lock held for up to the helper's 2 hours).
            \$nrconf{override_rc}{qr(^\\Q{$slug}-apply-updates.service\\E\$)} = 0;

            CONF;
    }

    public static function script(string $slug): string
    {
        return <<<SCRIPT
            #!/bin/bash
            # Managed by the control panel; do not edit by hand.
            #
            # Applies library updates once apt is done, instead of needrestart restarting services after every
            # package: PHP-FPM and the web server at once (each restart is a moment of 502s), the database
            # servers and Redis only while the panel's queue worker has no job (a restart breaks an installer or a
            # restore), however long that takes.
            #
            # Started after apt by /etc/apt/apt.conf.d/99{$slug}-apply-updates, which leaves the first file below.
            # The second one stands for it while this works, so a run that is killed is not forgotten. Until both
            # are gone {$slug}-apply-updates.timer starts this again every ten minutes; also when systemd,
            # replaced by the same update, forgot the start. What it did: journalctl -u {$slug}-apply-updates
            set -u

            pending=/run/{$slug}-apply-updates.pending
            working=\${pending%.pending}.working
            queue={$slug}-queue.service

            # Units whose restart failed, one per line: they may run no more, so needrestart does not list them.
            retry=\$(cat "\$pending" "\$working" 2>/dev/null)
            failed=""
            finished=0

            remember_what_is_owed() {
                if [ "\$finished" = 1 ] || printf '%s\\n%s\\n' "\$retry" "\$failed" >>"\$pending"; then
                    rm -f "\$working"
                fi
            }
            trap remember_what_is_owed EXIT
            trap 'exit 1' TERM INT

            apt_runs() { pgrep -x 'apt|apt-get|aptitude|dpkg' >/dev/null 2>&1 || pgrep -f 'bin/unattended-upgrade( |\$)' >/dev/null 2>&1; }

            panel_update_runs() { pgrep -f -- '-update/update-[0-9]+\\.sh' >/dev/null 2>&1; }

            # 30 quiet seconds, because unattended-upgrades pauses between packages; at most 2 hours.
            wait_for_apt() {
                local quiet=0
                for _ in \$(seq 1 720); do
                    if apt_runs; then
                        quiet=0
                    else
                        quiet=\$((quiet + 1))
                        [ "\$quiet" -ge 4 ] && return 0
                    fi
                    sleep 10
                done
                echo "apt is still running after two hours; looking again in a few minutes"
                return 1
            }

            # The units on an old library, into \$outdated. A scan that failed is not "nothing to do".
            scan() {
                local output
                if ! output=\$(timeout -k 10 900 needrestart -b 2>&1); then
                    echo "needrestart failed, looking again in a few minutes: \$(tail -n 1 <<<"\$output")"
                    return 1
                fi
                outdated=\$(sed -n 's/^NEEDRESTART-SVC: *//p' <<<"\$output")
            }

            # The units to refresh whose names match \$1: on an old library, or down since a restart that failed.
            units() {
                local unit
                for unit in \$(printf '%s\\n%s\\n' "\$outdated" "\$retry" | grep -E "^(\$1)\\.service\$" | sort -u); do
                    if grep -qxF "\$unit" <<<"\$outdated" || systemctl is-failed -q "\$unit"; then
                        echo "\$unit"
                    fi
                done
            }

            restart() {
                if systemctl restart "\$1" || { sleep 5; systemctl restart "\$1"; }; then
                    echo "restarted \$1"
                else
                    echo "could not restart \$1; trying again in a few minutes"
                    failed+="\$1"\$'\\n'
                fi
            }

            # Where the panel's backend is, from the queue worker's unit.
            backend() {
                systemctl show -p ExecStart --value "\$queue" 2>/dev/null | sed -n 's/.*argv\\[\\]=[^ ;]* \\([^ ;]*\\)\\/artisan .*/\\1/p' | head -n 1
            }

            # A few of the panel's requests work on a database for minutes, and a reload of PHP-FPM or a restart of
            # the web server cuts them off. They hold this lock, on descriptor 8 here (WorkerLock::during).
            wait_for_requests() {
                local file said=""
                file="\$(backend)/storage/framework/panel-requests.lock"
                [ -f "\$file" ] && exec 8<"\$file" || return 0
                for _ in \$(seq 1 360); do
                    flock -w 10 -x 8 && return 0
                    [ -n "\$said" ] || echo "waiting to refresh PHP-FPM and the web server: a task of the panel is running"
                    said=1
                done
                exec 8<&-
                echo "PHP-FPM and the web server are not refreshed yet (a task of the panel is running); looking again in a few minutes"
                return 1
            }

            refresh_web() {
                local unit
                for unit in \$(units '{$slug}-fpm|php[0-9.]+-fpm'); do
                    # USR2: a new master on the new libraries, the socket stays open.
                    if systemctl reload "\$unit"; then
                        echo "reloaded \$unit"
                    else
                        echo "could not reload \$unit"
                        restart "\$unit"
                    fi
                done
                for unit in \$(units 'nginx|apache2|lshttpd'); do
                    restart "\$unit"
                done
            }

            # Has the owner told needrestart not to restart this unit? Their settings, not the panel's ''.
            owner_says_no() {
                # shellcheck disable=SC2016 # Perl, not shell
                perl -e '
                    our %nrconf = (verbosity => 1, override_rc => {}, blacklist_rc => []); our \$LOGPREF = "";
                    do \$ARGV[1];
                    my @own = grep { \$ARGV[0] =~ /\$_/ && \$nrconf{override_rc}{\$_} ne "" } keys %{\$nrconf{override_rc}};
                    exit 0 if (\$nrconf{restart} // "") eq "l" || grep { !\$nrconf{override_rc}{\$_} } @own;
                    exit(\$nrconf{defno} && !@own ? 0 : 1);
                ' "\$1" "\${NEEDRESTART_CONF:-/etc/needrestart/needrestart.conf}" 2>/dev/null
            }

            # The databases first, then Redis. With an argument those that are down, otherwise those that run.
            databases() {
                local unit state
                for unit in \$(units 'mysql|mariadb|mongod|postgresql@.+') \$(units 'redis-server'); do
                    state=""
                    systemctl is-failed -q "\$unit" && state=down
                    [ "\$state" = "\${1:-}" ] || continue
                    owner_says_no "\$unit" || echo "\$unit"
                done
            }

            # Take the lock the queue worker holds while it has a job (WorkerLock), on descriptor 9. While this
            # script has it, the worker starts none. A free lock counts only when the running worker wrote its
            # process id into the file: one of an older panel release takes no lock, so what it does is not known.
            take_worker_lock() {
                local pid backend file
                reason="the queue worker does not say whether it has a job"
                pid=\$(systemctl show -p MainPID --value "\$queue" 2>/dev/null)
                backend=\$(backend)
                file="\$backend/storage/framework/queue-worker.lock"
                [ -n "\$backend" ] && [ -n "\$pid" ] && [ "\$pid" != 0 ] && [ -f "\$file" ] && exec 9<"\$file" || return 1
                if ! flock -w 10 -x 9; then
                    reason=\$(sed -n 2p "\$file" | tr -cd 'A-Za-z0-9_')
                    reason="\${reason:-a task of the panel} is running"
                elif [ "\$(sed -n 1p "\$file")" = "\$pid" ]; then
                    return 0
                fi
                exec 9<&-
                return 1
            }

            # 0 with the lock, 1 after an hour without, 2 when apt has run again meanwhile.
            wait_for_worker() {
                local reason said=""
                for _ in \$(seq 1 360); do
                    [ -e "\$pending" ] && return 2
                    if panel_update_runs; then
                        reason="an update of the panel is running"
                    elif take_worker_lock; then
                        return 0
                    fi
                    [ "\$reason" != "\$said" ] && echo "waiting to restart \$1: \$reason"
                    said=\$reason
                    sleep 10
                done
                echo "not restarted yet: \$1 (\$reason); looking again in a few minutes"
                return 1
            }

            while true; do
                printf '%s\\n%s\\n' "\$retry" "\$failed" >"\$working"
                rm -f "\$pending"
                retry+=\$'\\n'\$failed
                failed=""
                wait_for_apt || exit 1

                if ! command -v needrestart >/dev/null 2>&1; then
                    finished=1
                    exit 0
                fi

                scan || exit 1

                # What is down has nothing left to interrupt. The worker may even be waiting for it: without Redis it
                # cannot start.
                for unit in \$(databases down); do
                    restart "\$unit"
                done
                if [ -n "\$(units '{$slug}-fpm|php[0-9.]+-fpm|nginx|apache2|lshttpd')" ]; then
                    wait_for_requests || exit 1
                    refresh_web
                    exec 8<&-
                fi

                waiting=\$(databases | tr '\\n' ' ')
                if [ -n "\$waiting" ]; then
                    wait_for_worker "\${waiting% }"
                    case \$? in
                        1) exit 1 ;;
                        2) continue ;;
                    esac
                    if apt_runs; then
                        exec 9<&-
                        continue
                    fi
                    # Asked again: a package may have restarted one of them meanwhile.
                    scan || exit 1
                    for unit in \$(databases); do
                        restart "\$unit"
                    done
                    exec 9<&-
                fi

                retry=""
                # apt ran again while this was working, and could not start it a second time.
                [ -e "\$pending" ] && continue
                [ -z "\$failed" ] || exit 1
                finished=1
                exit 0
            done

            SCRIPT;
    }

    public static function unit(string $slug): string
    {
        return <<<UNIT
            [Unit]
            Description=Control panel: apply library updates to running services once apt is done
            ConditionPathExists=|/run/{$slug}-apply-updates.pending
            ConditionPathExists=|/run/{$slug}-apply-updates.working

            [Service]
            Type=oneshot
            ExecStart=/usr/local/sbin/{$slug}-apply-updates
            TimeoutStartSec=8h

            UNIT;
    }

    /** The unit's condition makes this cost nothing while no refresh is owed. */
    public static function timer(string $slug): string
    {
        return <<<'TIMER'
            [Unit]
            Description=Control panel: finish applying library updates that could not be applied yet

            [Timer]
            OnCalendar=*:0/10

            [Install]
            WantedBy=timers.target

            TIMER;
    }

    /**
     * Skipped for the installer's own apt runs, which set NEEDRESTART_SUSPEND.
     *
     * No double quote inside the command: apt's config strings cannot escape one, and a `\"` cut
     * the command in half (apt then reports an error after every package).
     */
    public static function aptHook(string $slug): string
    {
        return <<<HOOK
            // Managed by the control panel: once apt is done, apply library updates to the services running on them.
            DPkg::Post-Invoke { "if [ -z \${NEEDRESTART_SUSPEND:+x} ] && [ -d /run/systemd/system ]; then touch /run/{$slug}-apply-updates.pending; systemctl start --no-block {$slug}-apply-updates.service >/dev/null 2>&1 || true; fi"; };

            HOOK;
    }

    /**
     * The panel master's [global] section with a reload grace, or null when it already has one.
     *
     * Without process_control_timeout a reload kills the requests in flight (502), so the reload
     * this whole class relies on would not be gentle for the panel itself. The hosted-site master
     * already has it (FpmReloadGrace).
     */
    public static function masterWithGrace(string $master): ?string
    {
        if (preg_match('/^\s*process_control_timeout\s*=/m', $master) === 1) {
            return null;
        }

        $updated = preg_replace('/^\[global\][^\n]*\n/m', "\$0process_control_timeout = 30s\n", $master, 1, $count);

        return $count === 1 ? $updated : null;
    }

    public static function masterConfPath(string $phpVersion, string $slug): string
    {
        return "/etc/php/{$phpVersion}/fpm/php-fpm-{$slug}.conf";
    }
}
