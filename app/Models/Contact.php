<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'lifecycle_stage',
        'company_name',
        'opted_out_channels',
        'custom_fields',
        'tags',
        'is_muted',
    ];

    protected $casts = [
        'opted_out_channels' => 'array',
        'custom_fields' => 'array',
        'tags' => 'array',
        'is_muted' => 'boolean',
    ];

    protected $appends = [
        'company_name',
        'name',
    ];

    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ContactActivity::class)->orderBy('created_at', 'desc');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class)->orderBy('start_time', 'desc');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function getCompanyNameAttribute(): ?string
    {
        return $this->custom_fields['company_name'] ?? $this->custom_fields['company'] ?? null;
    }

    public function setCompanyNameAttribute(?string $value): void
    {
        $fields = $this->custom_fields ?? [];
        if ($value === null) {
            unset($fields['company_name']);
        } else {
            $fields['company_name'] = $value;
        }
        $this->custom_fields = $fields;
    }

    public function getPhoneNumberAttribute(): ?string
    {
        return $this->attributes['phone'] ?? null;
    }

    public function setPhoneNumberAttribute(?string $value): void
    {
        $this->attributes['phone'] = $value;
    }
}
