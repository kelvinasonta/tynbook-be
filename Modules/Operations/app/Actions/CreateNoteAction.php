<?php

namespace Modules\Operations\Actions;

use Modules\Workspace\Models\Business;
use Modules\Shared\Models\Tenant\InternalNote;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;

class CreateNoteAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): InternalNote
    {
        $note = InternalNote::create([
            'entity_type' => trim($validated['entity_type']),
            'entity_id' => (int) $validated['entity_id'],
            'body' => trim($validated['body']),
            'author_id' => $actor->id,
        ]);

        $this->audit->log($business, $actor, 'operations.note_created', $note, [
            'entity_type' => $note->entity_type,
            'entity_id' => $note->entity_id,
        ], $ipAddress);

        return $note;
    }
}
