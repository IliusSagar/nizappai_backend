<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class KnowledgeBase extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'description',
    ];

    protected $appends = [
        'total_chunks',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(KnowledgeSource::class);
    }

    public function chunks(): HasManyThrough
    {
        return $this->hasManyThrough(
            KnowledgeChunk::class,
            KnowledgeSource::class,
            'knowledge_base_id',
            'knowledge_source_id',
            'id',
            'id'
        );
    }

    public function getTotalChunksAttribute(): int
    {
        if (isset($this->attributes['chunks_count'])) {
            return (int) $this->attributes['chunks_count'];
        }
        if ($this->relationLoaded('chunks')) {
            return $this->chunks->count();
        }
        return $this->chunks()->count();
    }
}
