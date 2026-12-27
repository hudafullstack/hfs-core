<?php

namespace App\Exceptions\Server\WebServer;

use App\Exceptions\Server\ServerOperationException;

/**
 * The web server did not accept the configuration a change needs, so the change was taken back.
 *
 * The reason is often not the change itself: the test reads the whole server, so a mistake in one
 * site's own rule file refuses the changes of every other site.
 */
class WebServerConfigRefusedException extends ServerOperationException
{
    protected function messageKey(): string
    {
        return 'errors/web-server.config_refused';
    }

    protected function code(): string
    {
        return 'web_server_config_refused';
    }
}
