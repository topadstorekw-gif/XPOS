<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Stored manager alerts (cost changes, anti-fraud). Each one is also written to the audit log. */
class AlertService
{
    public function __construct(protected ActivityLogger $logger) {}

    public function raise(string $type, string $title, ?string $body, ?int $branchId, ?User $user, array $data = [], ?string $link = null, string $severity = 'warning', ?Model $subject = null): Alert
    {
        $alert = Alert::create([
            'type' => $type, 'severity' => $severity, 'title' => $title, 'body' => $body ? mb_substr($body, 0, 500) : null,
            'link' => $link, 'branch_id' => $branchId, 'user_id' => $user?->id, 'data' => $data ?: null,
        ]);
        $this->logger->log('alert.'.$type, $subject ?? $alert, ['title' => $title, 'body' => $body] + $data);

        return $alert;
    }
}
