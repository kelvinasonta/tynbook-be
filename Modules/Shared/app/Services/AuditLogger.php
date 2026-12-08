<?php

namespace Modules\Shared\Services;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    public function log(
        ?Business $business,
        ?User $user,
        string $action,
        ?Model $subject = null,
        array $metadata = [],
        ?string $ipAddress = null
    ): AuditLog {
        $actorLabel = $user?->name ?: ($user?->email ?: 'System');
        $subjectLabel = $subject ? class_basename($subject) : null;

        $enriched = [
            ...$metadata,
            'organization_name' => $business?->name,
        ];

        if ($user) {
            $enriched['actor_name'] = $user->name;
            $enriched['actor_email'] = $user->email;
            $enriched['actor_uuid'] = $user->uuid;
        }

        if ($subject && ! empty($subject->uuid)) {
            $enriched['subject_uuid'] = $subject->uuid;
        }

        if (! isset($enriched['summary'])) {
            $enriched['summary'] = $this->humanSummary($actorLabel, $action, $subjectLabel, $business?->name);
        }

        return AuditLog::create([
            'business_id' => $business?->id,
            'user_id' => $user?->id,
            'action' => $action,
            'subject_type' => $subjectLabel,
            'subject_id' => $subject?->getKey(),
            'metadata' => $enriched,
            'ip_address' => $ipAddress,
        ]);
    }

    private function humanSummary(
        string $actor,
        string $action,
        ?string $subject,
        ?string $businessName,
    ): string {
        $readableAction = str_replace(['.', '_'], ' ', $action);
        $target = $subject ? " on {$subject}" : '';
        $workspace = $businessName ? " in {$businessName}" : '';

        return "{$actor} performed \"{$readableAction}\"{$target}{$workspace}.";
    }

    /**
     * Compute field-level before/after diffs for audit metadata.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $fields
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $after, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old !== $new) {
                $changes[$field] = [
                    'from' => $old,
                    'to' => $new,
                ];
            }
        }

        return $changes;
    }
}
