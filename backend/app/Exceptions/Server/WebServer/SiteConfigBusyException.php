<?php

namespace App\Exceptions\Server\WebServer;

use App\Exceptions\Server\ServerOperationException;

/** Another change of the same site's web server files is running; nothing was changed. */
class SiteConfigBusyException extends ServerOperationException
{
    protected function messageKey(): string
    {
        return 'errors/server.busy';
    }
}
