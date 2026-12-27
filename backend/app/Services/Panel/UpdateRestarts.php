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
 * breaks an installer or a restore that is running. They are restarted once, when the panel has
 * nothing running (`panel:running-work`), after an hour at the latest. An update of the database's own
 * package still restarts it at once: its package script does that, not needrestart.
 *
 * install.sh writes the same four files (`keep_web_from_needrestart`, `install_apply_updates`);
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
            # A rule of your own for one of these stays valid. '' (not 0) marks the panel's rule: the script
            # restarts what has it, and leaves alone what your own 0 excludes.
            {
                my %panel = (
                    'mysql.service'              => qr(^mysql\\.service\$),
                    'mariadb.service'            => qr(^mariadb\\.service\$),
                    'mongod.service'             => qr(^mongod\\.service\$),
                    'postgresql@16-main.service' => qr(^postgresql\\@.+\\.service\$),
                    'redis-server.service'       => qr(^redis-server\\.service\$),
                );
                foreach my \$unit (sort keys %panel) {
                    next if grep { \$unit =~ /\$_/ } keys %{\$nrconf{override_rc}};
                    \$nrconf{override_rc}{\$panel{\$unit}} = '';
                }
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
            # servers and Redis when the panel has nothing running (a restart breaks an installer or a restore).
            # Started by /etc/apt/apt.conf.d/99{$slug}-apply-updates through {$slug}-apply-updates.service;
            # what it did: journalctl -u {$slug}-apply-updates
            set -u

            busy() { pgrep -x 'apt|apt-get|aptitude|dpkg' >/dev/null 2>&1 || pgrep -f 'bin/unattended-upgrade( |\$)' >/dev/null 2>&1; }

            outdated() { needrestart -b 2>/dev/null | sed -n 's/^NEEDRESTART-SVC: *//p'; }

            # Asked as the queue worker's user with its PHP. No answer counts as nothing running, so a panel that
            # does not work never keeps a security fix out.
            running_work() {
                local user command answer
                user=\$(systemctl show -p User --value {$slug}-queue.service 2>/dev/null)
                command=\$(systemctl show -p ExecStart --value {$slug}-queue.service 2>/dev/null | sed -n 's/.*argv\\[\\]=\\([^;]*\\/artisan\\) .*/\\1/p' | head -n 1)
                [ -n "\$user" ] && [ -n "\$command" ] || return 0
                # shellcheck disable=SC2086 # the interpreter and artisan, two words
                answer=\$(timeout 60 runuser -u "\$user" -- \$command panel:running-work 2>/dev/null | tail -n 1)
                case "\$answer" in "running: "*) echo "\${answer#running: }" ;; esac
            }

            # Wait for 30 quiet seconds (unattended-upgrades pauses between packages), at most \$1 times 10
            # seconds. With a second argument the panel's own work counts too, and the reason goes to the log.
            wait_until_quiet() {
                local quiet=0 reason said=""
                for _ in \$(seq 1 "\$1"); do
                    reason=""
                    if busy; then
                        reason="apt"
                    elif [ -n "\${2:-}" ]; then
                        reason=\$(running_work)
                    fi
                    if [ -n "\$reason" ]; then
                        quiet=0
                        [ -n "\${2:-}" ] && [ "\$reason" != "\$said" ] && echo "waiting to restart \$2: \$reason is running"
                        said=\$reason
                    else
                        quiet=\$((quiet + 1))
                        [ "\$quiet" -ge 3 ] && return 0
                    fi
                    sleep 10
                done
                return 1
            }

            refresh_web() {
                local unit
                for unit in \$(outdated); do
                    case "\$unit" in
                        {$slug}-fpm.service|php[0-9]*-fpm.service)
                            # USR2: a new master on the new libraries, the socket stays open.
                            if systemctl reload "\$unit"; then
                                echo "reloaded \$unit"
                            elif systemctl restart "\$unit"; then
                                echo "restarted \$unit (reload failed)"
                            fi
                            ;;
                        nginx.service|apache2.service|lshttpd.service)
                            systemctl restart "\$unit" && echo "restarted \$unit"
                            ;;
                    esac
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

            # The databases first, then Redis.
            databases() {
                local units unit
                units=\$(outdated)
                for unit in \$(grep -E '^(mysql|mariadb|mongod|postgresql@.+)\\.service\$' <<<"\$units") \$(grep -x 'redis-server.service' <<<"\$units"); do
                    owner_says_no "\$unit" || echo "\$unit"
                done
            }

            wait_until_quiet 720

            command -v needrestart >/dev/null 2>&1 || exit 0

            refresh_web

            waiting=\$(databases | tr '\\n' ' ')
            [ -n "\$waiting" ] || exit 0

            wait_until_quiet 360 "\${waiting% }" || echo "still busy after an hour; restarting anyway"

            # Asked again: a package may have restarted one of them meanwhile.
            for unit in \$(databases); do
                if systemctl restart "\$unit"; then
                    echo "restarted \$unit"
                else
                    echo "could not restart \$unit"
                fi
            done

            # An apt run during the wait could not start this script again.
            refresh_web

            exit 0

            SCRIPT;
    }

    public static function unit(string $slug): string
    {
        return <<<UNIT
            [Unit]
            Description=Control panel: apply library updates to running services once apt is done

            [Service]
            Type=oneshot
            ExecStart=/usr/local/sbin/{$slug}-apply-updates
            TimeoutStartSec=5h

            UNIT;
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
            // Managed by the control panel: once apt is done, apply library updates to PHP-FPM and the web server.
            DPkg::Post-Invoke { "if [ -z \${NEEDRESTART_SUSPEND:+x} ] && [ -d /run/systemd/system ]; then systemctl start --no-block {$slug}-apply-updates.service >/dev/null 2>&1 || true; fi"; };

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
