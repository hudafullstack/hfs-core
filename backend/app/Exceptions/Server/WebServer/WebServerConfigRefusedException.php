<?php

namespace App\Exceptions\Server\WebServer;

use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Exceptions\Server\ServerOperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The web server did not accept the configuration a change needs, so the change was taken back.
 *
 * The reason is often not the change itself: the test reads the whole server, so a mistake in one
 * site's own rule file refuses the changes of every other site. Hence 500, not 422.
 */
class WebServerConfigRefusedException extends ServerOperationException
{
    public function __construct(string $reference, public readonly string $step = 'test_config', public readonly ?string $reason = null)
    {
        parent::__construct($reference);
    }

    public static function from(ProvisioningFailedException $exception): self
    {
        return new self($exception->reference, $exception->step, $exception->reason);
    }

    protected function messageKey(): string
    {
        // The files are not back: say so, "nothing was changed" would be wrong.
        return $this->step === 'restore_config' ? 'errors/web-server.config_not_restored' : 'errors/web-server.config_refused';
    }

    protected function code(): string
    {
        return $this->step === 'restore_config' ? 'web_server_config_not_restored' : 'web_server_config_refused';
    }

    /** `step` and `reason` as a refused main domain answers them. */
    public function render(Request $request): JsonResponse
    {
        $response = parent::render($request);

        return $response->setData($response->getData(true) + ['step' => $this->step, 'reason' => $this->reason]);
    }
}
