<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;

/** Writes the immutable audit trail (who, branch, when, before / after). */
class ActivityLogger
{
    public function log(string $action, ?Model $subject = null, array $properties = []): void
    {
        $user = auth()->user();

        ActivityLog::create([
            'user_id' => $user?->id,
            'branch_id' => $properties['branch_id'] ?? $subject?->branch_id ?? $user?->branch_id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'properties' => $properties ?: null,
            'ip_address' => request()?->ip(),
        ]);
    }

    /** Sensitive change with explicit before / after values. */
    public function change(string $action, ?Model $subject, ?array $before, ?array $after, array $extra = []): void
    {
        $this->log($action, $subject, array_merge(['before' => $before, 'after' => $after], $extra));
    }
}
