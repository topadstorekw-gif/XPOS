<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A file of the media library (JPG / PNG / WEBP on the public disk, PDF on the private disk). */
class MediaFile extends Model
{
    protected $fillable = ['branch_id', 'folder_id', 'name', 'disk', 'path', 'mime', 'size', 'created_by'];

    protected $casts = ['size' => 'integer'];

    protected $hidden = ['path', 'disk'];

    protected $appends = ['url', 'kind'];

    public function folder(): BelongsTo
    {
        return $this->belongsTo(MediaFolder::class, 'folder_id');
    }

    public function getKindAttribute(): string
    {
        return str_starts_with($this->mime, 'image/') ? 'image' : 'pdf';
    }

    /** Images: public URL (versioned). PDF: null — read through GET /media/files/{id}/raw (login + branch). */
    public function getUrlAttribute(): ?string
    {
        return $this->disk === 'public' ? Storage::disk('public')->url($this->path).'?v='.($this->updated_at?->timestamp ?? 0) : null;
    }
}
