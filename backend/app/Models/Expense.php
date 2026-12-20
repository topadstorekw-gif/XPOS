<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use SoftDeletes;

    public const CATEGORIES = [
        'rent' => 'إيجار', 'salaries' => 'رواتب', 'utilities' => 'كهرباء وماء', 'internet' => 'إنترنت واتصالات',
        'maintenance' => 'صيانة', 'marketing' => 'تسويق', 'transport' => 'نقل وتوصيل', 'supplies' => 'مستلزمات', 'other' => 'أخرى',
    ];

    protected $fillable = ['title', 'category', 'amount', 'expense_date', 'method', 'branch_id', 'user_id', 'cash_session_id', 'notes', 'attachment_path', 'attachment_name'];

    protected $hidden = ['attachment_path'];

    protected $appends = ['has_attachment'];

    public function getHasAttachmentAttribute(): bool
    {
        return (bool) $this->attachment_path;
    }

    protected $casts = ['amount' => 'float', 'expense_date' => 'date:Y-m-d'];

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
