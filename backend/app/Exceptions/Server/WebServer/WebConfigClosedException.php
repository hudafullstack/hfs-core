<?php

namespace App\Exceptions\Server\WebServer;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * An edit in Web Configuration that cannot be taken now, because it would be lost or would undo
 * something. 409, with a code for the page: nothing is wrong with the text.
 */
class WebConfigClosedException extends Exception
{
    private function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    /** A certificate is being issued; it ends by rewriting the vhost. */
    public static function certificatePending(): self
    {
        return new self('certificate_pending');
    }

    /** The vhost is not the one the edit started from. */
    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile');
    }

    /** An answer, not a fault: nothing for the error log. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => __('web_config.errors.'.$this->reason), 'code' => $this->reason], 409);
    }
}
