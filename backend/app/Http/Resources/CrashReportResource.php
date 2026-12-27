<?php

namespace App\Http\Resources;

use App\Models\CrashReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CrashReport
 */
class CrashReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'place' => $this->place,
            'times' => $this->times,
            'first_at' => $this->first_at->format('d-m-Y H:i:s'),
            'last_at' => $this->last_at->format('d-m-Y H:i:s'),
            // null = waiting to be sent.
            'sent_at' => $this->sent_at?->format('d-m-Y H:i:s'),
            // Word for word what is sent.
            'event' => $this->event,
        ];
    }
}
