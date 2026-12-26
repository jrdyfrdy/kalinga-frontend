<?php

namespace App\Services;

use App\Models\Incident;

/** What happened to a patient's SOS: where it was recorded, and who, if anyone, is on it. */
final readonly class SosReceipt
{
    public function __construct(public Incident $incident)
    {
    }

    /** @return array{incident_id: int, status: string, responder: array{id: int, name: string}|null} */
    public function toArray(): array
    {
        $responder = $this->incident->furthestAssignment()?->responder;

        return [
            'incident_id' => $this->incident->id,
            'status' => $this->incident->status,
            'responder' => $responder ? ['id' => $responder->id, 'name' => $responder->name] : null,
        ];
    }
}
