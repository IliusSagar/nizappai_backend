<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Services\EncryptionService;

class ChannelConnection extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'channel_type',
        'name',
        'status',
        'credentials',
    ];

    protected $appends = [
        'webhook_url',
        'identifier',
    ];

    /**
     * Get unique connection callback webhook URL.
     */
    public function getWebhookUrlAttribute(): string
    {
        return \App\Providers\AppServiceProvider::getBackendUrl() . "/api/webhooks/channel/{$this->id}";
    }

    /**
     * Get unique external identifier (phone ID, page ID, account ID, bot username, etc.).
     */
    public function getIdentifierAttribute(): ?string
    {
        $creds = $this->decrypted_credentials;
        return $creds['phone_number_id'] 
            ?? ($creds['page_id'] 
            ?? ($creds['instagram_business_account_id'] 
            ?? ($creds['instagram_account_id'] 
            ?? ($creds['bot_username'] 
            ?? ($creds['email_address'] 
            ?? ($creds['twilio_phone_number'] 
            ?? ($creds['vonage_phone_number'] 
            ?? ($creds['plivo_phone_number'] 
            ?? ($creds['telnyx_phone_number']
            ?? ($creds['messagebird_phone_number']
            ?? ($creds['sinch_phone_number']
            ?? ($creds['open_id'] 
            ?? ($creds['author_urn'] ?? null)))))))))))));
    }

    /**
     * Get decrypted credentials as array.
     */
    public function getDecryptedCredentialsAttribute(): array
    {
        return $this->credentials ? json_decode(EncryptionService::decrypt($this->credentials), true) : [];
    }

    /**
     * Encrypt credentials array on set.
     */
    public function setCredentialsAttribute(array $value): void
    {
        $this->attributes['credentials'] = EncryptionService::encrypt(json_encode($value));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function socialPostChannels(): HasMany
    {
        return $this->hasMany(SocialPostChannel::class);
    }

    public function socialPosts()
    {
        return $this->belongsToMany(SocialPost::class, 'social_post_channels')
            ->withPivot(['id', 'platform', 'status', 'external_post_id', 'permalink', 'error_message', 'published_at'])
            ->withTimestamps();
    }

    public function assignedUsers()
    {
        return $this->belongsToMany(User::class, 'channel_connection_tenant_user', 'channel_connection_id', 'tenant_user_id')
            ->withTimestamps();
    }
}
