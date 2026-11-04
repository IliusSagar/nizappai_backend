<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class QuickReply extends Model
{
    use HasFactory, BelongsToTenant, SoftDeletes;

    protected $table = 'quick_replies';

    protected $fillable = [
        'tenant_id',
        'created_by',
        'name',
        'shortcut',
        'trigger_keywords',
        'match_type',
        'channel_target_type',
        'body',
        'media_url',
        'media_type',
        'is_active',
        'auto_reply_enabled',
        'usage_count',
        'last_used_at',
    ];

    protected $casts = [
        'trigger_keywords' => 'array',
        'is_active' => 'boolean',
        'auto_reply_enabled' => 'boolean',
        'usage_count' => 'integer',
        'last_used_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(
            ChannelConnection::class,
            'quick_reply_channels',
            'quick_reply_id',
            'channel_connection_id'
        )->withTimestamps();
    }

    public function quickReplyChannels(): HasMany
    {
        return $this->hasMany(QuickReplyChannel::class, 'quick_reply_id');
    }

    /**
     * Check whether this quick reply matches an incoming text message.
     */
    public function matchesText(string $text): bool
    {
        $cleanText = trim(mb_strtolower($text));
        if ($cleanText === '') {
            return false;
        }

        // Punctuation-stripped version for robust natural language matching
        $cleanPunctuation = trim($cleanText, " \t\n\r\0\x0B.,!?:;\"'()[]{}~#*");

        $keywords = is_array($this->trigger_keywords)
            ? $this->trigger_keywords
            : (is_string($this->trigger_keywords) ? json_decode($this->trigger_keywords, true) : []);

        if (!is_array($keywords)) {
            $keywords = [];
        }

        // Direct shortcut check (e.g., "/pricing" or "pricing")
        if (!empty($this->shortcut)) {
            $shortcut = trim(mb_strtolower($this->shortcut));
            $shortcutWithoutSlash = ltrim($shortcut, '/');
            if ($cleanText === $shortcut || $cleanText === $shortcutWithoutSlash || 
                $cleanPunctuation === $shortcut || $cleanPunctuation === $shortcutWithoutSlash) {
                return true;
            }
            if ($shortcut !== '') $keywords[] = $shortcut;
            if ($shortcutWithoutSlash !== '') $keywords[] = $shortcutWithoutSlash;
        }

        $keywords = array_values(array_unique(array_filter(array_map(function ($kw) {
            return is_string($kw) ? trim($kw) : '';
        }, $keywords))));

        if (empty($keywords)) {
            return false;
        }

        $matchType = $this->match_type ?: 'contains';

        foreach ($keywords as $keyword) {
            $kw = mb_strtolower($keyword);
            if ($kw === '') continue;

            if ($matchType === 'exact') {
                if ($cleanText === $kw || $cleanPunctuation === $kw) {
                    return true;
                }
            } elseif ($matchType === 'starts_with') {
                if (str_starts_with($cleanText, $kw) || str_starts_with($cleanPunctuation, $kw)) {
                    return true;
                }
            } else { // 'contains'
                // Word boundary check for short words (<= 3 chars like "hi", "ok") to prevent false positives in "this", "think", etc.
                if (mb_strlen($kw) <= 3) {
                    if (preg_match('/\b' . preg_quote($kw, '/') . '\b/u', $cleanText) ||
                        preg_match('/\b' . preg_quote($kw, '/') . '\b/u', $cleanPunctuation)) {
                        return true;
                    }
                } else {
                    if (str_contains($cleanText, $kw) || str_contains($cleanPunctuation, $kw)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Check if this quick reply is linked/applicable to the given channel connection.
     */
    public function isApplicableToChannel(int $channelConnectionId): bool
    {
        if ($this->channel_target_type === 'all') {
            return true;
        }

        if ($this->relationLoaded('channels')) {
            return $this->channels->contains('id', $channelConnectionId);
        }

        return $this->channels()->where('channel_connections.id', $channelConnectionId)->exists();
    }

    /**
     * Interpolate all contact, agent, and channel placeholders in the body.
     * Supports both single `{var}` and double `{{var}}` template syntax with optional spacing.
     */
    public function formatBodyForContact(?Contact $contact = null, ?User $user = null, ?ChannelConnection $channel = null): string
    {
        $text = $this->body ?? '';
        if ($text === '') {
            return '';
        }

        $firstName = $contact?->first_name ?: '';
        $lastName = $contact?->last_name ?: '';
        $fullName = trim("{$firstName} {$lastName}") ?: ($firstName ?: 'there');
        $email = $contact?->email ?: '';
        $phone = $contact?->phone ?: '';
        $company = $contact?->company_name
            ?: ($contact?->custom_fields['company_name'] ?? $contact?->custom_fields['company'] ?? null)
            ?: ($user?->tenant?->company_name ?? null)
            ?: ($contact?->tenant?->company_name ?? null)
            ?: ($channel?->name ?: '');
        $agentName = $user ? trim("{$user->first_name} {$user->last_name}") : 'Support';
        if ($agentName === '') $agentName = $user?->name ?: 'Support';
        $channelName = $channel?->name ?: 'Support';

        // 1. Double curly braces with optional whitespace (e.g. {{ contact.first_name }}, {{ contact_name }}, {{ company }})
        $doubleMap = [
            '/(?:\{\{\s*(?:contact\.name|contact_name|name)\s*\}\})/i' => $fullName,
            '/(?:\{\{\s*(?:contact\.first_name|first_name|contact_first_name)\s*\}\})/i' => $firstName ?: 'there',
            '/(?:\{\{\s*(?:contact\.last_name|last_name|contact_last_name)\s*\}\})/i' => $lastName,
            '/(?:\{\{\s*(?:contact\.email|email|contact_email)\s*\}\})/i' => $email,
            '/(?:\{\{\s*(?:contact\.phone|phone|contact_phone)\s*\}\})/i' => $phone,
            '/(?:\{\{\s*(?:company|company_name|contact\.company)\s*\}\})/i' => $company,
            '/(?:\{\{\s*(?:agent_name|user_name)\s*\}\})/i' => $agentName,
            '/(?:\{\{\s*channel_name\s*\}\})/i' => $channelName,
        ];

        foreach ($doubleMap as $pattern => $val) {
            $text = preg_replace($pattern, $val, $text);
        }

        $replacements = [
            // Full Name
            '{contact_name}' => $fullName,
            '{contact.name}' => $fullName,
            '{name}' => $fullName,
            // First Name
            '{first_name}' => $firstName ?: 'there',
            '{contact.first_name}' => $firstName ?: 'there',
            '{contact_first_name}' => $firstName ?: 'there',
            // Last Name
            '{last_name}' => $lastName,
            '{contact.last_name}' => $lastName,
            '{contact_last_name}' => $lastName,
            // Email
            '{email}' => $email,
            '{contact.email}' => $email,
            '{contact_email}' => $email,
            // Phone
            '{phone}' => $phone,
            '{contact.phone}' => $phone,
            '{contact_phone}' => $phone,
            // Company
            '{company}' => $company,
            '{company_name}' => $company,
            '{contact.company}' => $company,
            // Agent / User
            '{agent_name}' => $agentName,
            '{user_name}' => $agentName,
            // Channel
            '{channel_name}' => $channelName,
        ];

        // 2. Single curly braces case-insensitive
        foreach ($replacements as $search => $replace) {
            $pattern = '/' . preg_quote($search, '/') . '/i';
            $text = preg_replace($pattern, $replace, $text);
        }

        return $text;
    }
}
