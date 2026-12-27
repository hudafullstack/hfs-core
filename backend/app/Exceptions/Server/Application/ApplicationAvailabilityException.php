<?php

namespace App\Exceptions\Server\Application;

use App\Exceptions\Server\ServerOperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApplicationAvailabilityException extends ServerOperationException
{
    /**
     * @param  ?string  $reason  the {@see ProvisioningFailedException::$reason}
     *                           code of the step that refused, when there was one.
     */
    public function __construct(string $reference, public readonly ?string $reason = null)
    {
        parent::__construct($reference);
    }

    protected function messageKey(): string
    {
        return 'errors/application.availability_failed';
    }

    /**
     * The reason, when the step that refused gave one (F3).
     *
     * Resuming a container site re-applies its compose file, and that can be
     * refused for a reason the panel already knows and has already put into
     * words — the container keeps restarting, the registry refused the pull.
     * The generic "failed on the server" threw that away and left a reference
     * only someone with the server-ops log can use, so the user could not tell
     * "wait a minute" from "something is broken".
     *
     * Only a reason {@see ProvisioningFailedException::describe()} has words for
     * is shown, among them the sentences of the compose check: a file an update's
     * stricter rules refuse is the owner's to change, and only they say what in
     * it. An unknown code falls back to the message this always gave. Additive:
     * `code`, `reference` and the status are what they were; `reason` is a new
     * key a client may branch on.
     */
    public function render(Request $request): JsonResponse
    {
        $response = parent::render($request);
        $why = ProvisioningFailedException::describe($this->reason);

        if ($why === null) {
            return $response;
        }

        $body = $response->getData(true);
        $body['message'] = __('errors/application.availability_failed_because', ['reason' => $why]);
        $body['reason'] = $this->reason;

        return $response->setData($body);
    }
}
