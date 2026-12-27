<?php

namespace App\Models;

use App\Services\CrashReports\CrashReporter;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One error of the panel itself, as it is sent ({@see CrashReporter}).
 *
 * @property array<string, mixed> $event
 * @property int $times
 * @property int $attempts
 * @property Carbon $first_at
 * @property Carbon $last_at
 * @property Carbon $send_after
 * @property Carbon|null $sent_at
 */
#[Fillable(['event_id', 'fingerprint', 'kind', 'title', 'place', 'event', 'times', 'first_at', 'last_at', 'send_after', 'attempts', 'sent_at'])]
class CrashReport extends Model
{
    public $timestamps = false;

    /** The same error once more, before it was sent. */
    public function happenedAgain(): void
    {
        $this->times++;
        $this->last_at = now();
        $this->event = [
            ...$this->event,
            'timestamp' => $this->last_at->toIso8601ZuluString(),
            'extra' => [...($this->event['extra'] ?? []), 'times' => $this->times],
        ];
        $this->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => 'array',
            'times' => 'integer',
            'attempts' => 'integer',
            'first_at' => 'datetime',
            'last_at' => 'datetime',
            'send_after' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
