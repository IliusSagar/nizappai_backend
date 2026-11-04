<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageTemplate extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'message_templates';

    protected $fillable = [
        'tenant_id',
        'channel_connection_id',
        'name',
        'type',
        'category',
        'language',
        'status',
        'meta_template_id',
        'content',
    ];

    protected $casts = [
        'content' => 'array',
    ];

    /**
     * Relationship to channel connection.
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    /**
     * Get a strictly Meta-compliant template slug name (lowercase alphanumeric and underscores only, no consecutive or boundary underscores).
     */
    public function getCleanMetaName(): string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', trim($this->name ?? '')));
        $clean = preg_replace('/_+/', '_', $clean);
        $clean = trim($clean, '_');
        return !empty($clean) ? $clean : 'template_' . ($this->id ?: uniqid());
    }

    /**
     * Normalize language code to Meta Graph API format (e.g. 'en_US', 'es_ES', 'hi_IN').
     */
    public function getNormalizedMetaLanguage(): string
    {
        $lang = strtolower(trim($this->language ?: 'en_US'));
        $map = [
            'en' => 'en_US',
            'es' => 'es_ES',
            'pt' => 'pt_BR',
            'hi' => 'hi_IN',
            'fr' => 'fr_FR',
            'de' => 'de_DE',
            'it' => 'it_IT',
            'ar' => 'ar',
            'id' => 'id',
            'ru' => 'ru',
            'tr' => 'tr',
            'zh' => 'zh_CN',
            'ja' => 'ja',
            'ko' => 'ko',
        ];
        return $map[$lang] ?? ($this->language ?: 'en_US');
    }

    /**
     * Normalize category to Meta Graph API specification (UTILITY, MARKETING, AUTHENTICATION).
     */
    public function getNormalizedMetaCategory(): string
    {
        $cat = strtoupper(trim($this->category ?: 'MARKETING'));
        if (!in_array($cat, ['UTILITY', 'MARKETING', 'AUTHENTICATION'])) {
            $cat = 'MARKETING';
        }
        return $cat;
    }

    /**
     * Compile drag-and-drop email blocks or HTML content into responsive HTML string with variables interpolated.
     */
    public function compileHtml(?Contact $contact = null, ?User $user = null): string
    {
        $content = $this->content ?? [];
        $html = '';

        if (!empty($content['blocks']) && is_array($content['blocks'])) {
            foreach ($content['blocks'] as $block) {
                $type = $block['type'] ?? 'paragraph';
                $text = $block['content'] ?? '';

                switch ($type) {
                    case 'header':
                        $html .= '<h2 style="font-size: 22px; font-weight: 800; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; color: #0A0A0A; margin: 12px 0 16px;">' . e($text) . '</h2>';
                        break;
                    case 'paragraph':
                        $html .= '<p style="font-size: 14px; line-height: 1.6; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; color: #4A4A4A; margin-bottom: 16px;">' . nl2br(e($text)) . '</p>';
                        break;
                    case 'button':
                        $url = $block['url'] ?? '#';
                        $html .= '<div style="margin: 20px 0;"><a href="' . e($url) . '" style="background-color: #0A0A0A; color: #FFFFFF; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; padding: 10px 20px; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 13px; display: inline-block;">' . e($text) . '</a></div>';
                        break;
                    case 'divider':
                        $html .= '<hr style="border: 0; border-top: 1px solid #E8E8E6; margin: 24px 0;" />';
                        break;
                    case 'image':
                        $src = $block['src'] ?? '';
                        if (!empty($src)) {
                            $html .= '<div style="margin-bottom: 16px;"><img src="' . e($src) . '" alt="" style="max-width: 100%; height: auto; border-radius: 6px;" /></div>';
                        }
                        break;
                }
            }
        } elseif (!empty($content['html'])) {
            $html = (string)$content['html'];
        } elseif (!empty($content['body'])) {
            $html = is_string($content['body']) ? nl2br(e($content['body'])) : '';
        }

        return $this->interpolateVariables($html, $contact, $user);
    }

    /**
     * Compile WhatsApp template components into formatted WhatsApp Markdown text (for Baileys or text fallback).
     */
    public function compileWhatsAppText(?Contact $contact = null, ?User $user = null): string
    {
        $content = $this->content ?? [];
        $parts = [];

        // 1. Header
        if (!empty($content['header']['text'])) {
            $parts[] = '*' . trim($content['header']['text']) . '*';
        }

        // 2. Body
        if (!empty($content['body']['text'])) {
            $parts[] = trim($content['body']['text']);
        }

        // 3. Carousel cards (if carousel template)
        if (!empty($content['carousel']['cards']) && is_array($content['carousel']['cards'])) {
            $cardIndex = 1;
            foreach ($content['carousel']['cards'] as $card) {
                $cardText = "━━━━━━━━━━\n📦 *Card #{$cardIndex}*";
                if (!empty($card['body']['text'])) {
                    $cardText .= "\n" . trim($card['body']['text']);
                }
                if (!empty($card['buttons']) && is_array($card['buttons'])) {
                    foreach ($card['buttons'] as $btn) {
                        $cardText .= "\n🔘 " . ($btn['text'] ?? 'Action');
                    }
                }
                $parts[] = $cardText;
                $cardIndex++;
            }
        }

        // 4. Footer
        if (!empty($content['footer']['text'])) {
            $parts[] = '_' . trim($content['footer']['text']) . '_';
        }

        // 5. Buttons
        if (!empty($content['buttons']) && is_array($content['buttons'])) {
            $btnLines = [];
            foreach ($content['buttons'] as $btn) {
                $bType = $btn['type'] ?? 'quick_reply';
                $bText = $btn['text'] ?? 'Click';
                if ($bType === 'url') {
                    $btnLines[] = "🔗 [{$bText}]: " . ($btn['url'] ?? '');
                } elseif ($bType === 'phone') {
                    $btnLines[] = "📞 [{$bText}]: " . ($btn['phone_number'] ?? '');
                } elseif ($bType === 'copy_code') {
                    $btnLines[] = "🏷️ Code: " . ($btn['coupon_code'] ?? $bText);
                } else {
                    $btnLines[] = "🔘 [{$bText}]";
                }
            }
            if (!empty($btnLines)) {
                $parts[] = implode("\n", $btnLines);
            }
        }

        $raw = implode("\n\n", $parts);
        return $this->interpolateVariables($raw, $contact, $user);
    }

    /**
     * Interpolate all dynamic contact and agent variables (supports both single/double braces and numbered placeholders).
     */
    public function interpolateVariables(string $text, ?Contact $contact = null, ?User $user = null): string
    {
        if ($text === '') {
            return '';
        }

        $firstName = $contact?->first_name ?: 'there';
        $lastName = $contact?->last_name ?: '';
        $fullName = trim("{$firstName} {$lastName}") ?: $firstName;
        $email = $contact?->email ?: '';
        $phone = $contact?->phone ?: '';
        $company = $contact?->company_name ?: ($user?->tenant?->company_name ?: '');
        $agentName = $user ? trim("{$user->first_name} {$user->last_name}") : 'Support';
        if ($agentName === '') $agentName = $user?->name ?: 'Support';

        $replacements = [
            '{{1}}' => $firstName,
            '{{2}}' => $lastName ?: $fullName,
            '{{3}}' => $email ?: $company,
            '{{4}}' => $phone ?: $agentName,
            '{{ contact.first_name }}' => $firstName,
            '{{contact.first_name}}' => $firstName,
            '{{ contact.last_name }}' => $lastName,
            '{{contact.last_name}}' => $lastName,
            '{{ contact.name }}' => $fullName,
            '{{contact.name}}' => $fullName,
            '{{ contact.email }}' => $email,
            '{{contact.email}}' => $email,
            '{{ contact.phone }}' => $phone,
            '{{contact.phone}}' => $phone,
            '{{ company }}' => $company,
            '{{company}}' => $company,
            '{first_name}' => $firstName,
            '{last_name}' => $lastName,
            '{contact_name}' => $fullName,
            '{email}' => $email,
            '{phone}' => $phone,
            '{company_name}' => $company,
            '{agent_name}' => $agentName,
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $text);
    }

    /**
     * Build strict Meta Graph API components payload adhering to official Meta specifications.
     */
    public function buildMetaComponents(array $customExamples = []): array
    {
        $content = $this->content ?? [];
        $components = [];

        // 1. CAROUSEL FORMAT
        if (($content['format'] ?? '') === 'carousel' || !empty($content['carousel']['cards'])) {
            if (!empty($content['body']['text'])) {
                $components[] = [
                    'type' => 'BODY',
                    'text' => substr(trim($content['body']['text']), 0, 1024)
                ];
            }

            $cards = [];
            $rawCards = $content['carousel']['cards'] ?? [];
            foreach ($rawCards as $card) {
                $cardComponents = [];

                $format = strtoupper($card['header']['format'] ?? 'IMAGE');
                if (!in_array($format, ['IMAGE', 'VIDEO'])) $format = 'IMAGE';
                $mediaUrl = $card['header']['media_url'] ?? ($card['header']['url'] ?? 'https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80');

                $cardComponents[] = [
                    'type' => 'HEADER',
                    'format' => $format,
                    'example' => [
                        'header_handle' => [$mediaUrl]
                    ]
                ];

                if (!empty($card['body']['text'])) {
                    $cardComponents[] = [
                        'type' => 'BODY',
                        'text' => substr(trim($card['body']['text']), 0, 160)
                    ];
                }

                if (!empty($card['buttons']) && is_array($card['buttons'])) {
                    $cButtons = [];
                    foreach (array_slice($card['buttons'], 0, 2) as $btn) {
                        $bType = $btn['type'] ?? 'quick_reply';
                        $bText = substr(trim($btn['text'] ?? 'Action'), 0, 25);
                        if ($bType === 'url') {
                            $cButtons[] = ['type' => 'URL', 'text' => $bText, 'url' => $btn['url'] ?? 'https://whatsomni.io'];
                        } elseif ($bType === 'phone') {
                            $cButtons[] = ['type' => 'PHONE_NUMBER', 'text' => $bText, 'phone_number' => $btn['phone_number'] ?? '+1234567890'];
                        } else {
                            $cButtons[] = ['type' => 'QUICK_REPLY', 'text' => $bText];
                        }
                    }
                    if (!empty($cButtons)) {
                        $cardComponents[] = [
                            'type' => 'BUTTONS',
                            'buttons' => $cButtons
                        ];
                    }
                }

                $cards[] = ['components' => $cardComponents];
            }

            $components[] = [
                'type' => 'CAROUSEL',
                'cards' => $cards
            ];
        } else {
            // STANDARD SINGLE TEMPLATE
            // 1. HEADER
            if (!empty($content['header'])) {
                $header = $content['header'];
                $hFormat = strtoupper($header['format'] ?? 'TEXT');
                if (in_array($hFormat, ['IMAGE', 'VIDEO', 'DOCUMENT'])) {
                    $mediaUrl = $header['media_url'] ?? ($header['url'] ?? 'https://images.unsplash.com/photo-1557804506-669a67965ba0?w=600&q=80');
                    $components[] = [
                        'type' => 'HEADER',
                        'format' => $hFormat,
                        'example' => [
                            'header_handle' => [$mediaUrl]
                        ]
                    ];
                } elseif (!empty($header['text'])) {
                    $headerText = substr(trim($header['text']), 0, 60);
                    $hComp = [
                        'type' => 'HEADER',
                        'format' => 'TEXT',
                        'text' => $headerText
                    ];
                    if (preg_match('/\{\{1\}\}/', $headerText)) {
                        $hComp['example'] = [
                            'header_text' => [$header['example'] ?? 'Alert']
                        ];
                    }
                    $components[] = $hComp;
                }
            }

            // 2. BODY
            if (!empty($content['body']['text'])) {
                $bodyText = substr(trim($content['body']['text']), 0, 1024);
                $bodyComp = [
                    'type' => 'BODY',
                    'text' => $bodyText
                ];

                // Extract {{1}}, {{2}}, etc. and generate required example payload
                preg_match_all('/\{\{(\d+)\}\}/', $bodyText, $matches);
                if (!empty($matches[1])) {
                    $indices = array_unique($matches[1]);
                    sort($indices, SORT_NUMERIC);
                    $examplesRow = [];
                    foreach ($indices as $idx) {
                        $examplesRow[] = $customExamples[$idx] ?? "Sample {$idx}";
                    }
                    $bodyComp['example'] = [
                        'body_text' => [$examplesRow]
                    ];
                }

                $components[] = $bodyComp;
            }

            // 3. FOOTER
            if (!empty($content['footer']['text'])) {
                $footerText = substr(trim($content['footer']['text']), 0, 60);
                $footerText = preg_replace('/\{\{[^}]+\}\}/', '', $footerText);
                if (!empty($footerText)) {
                    $components[] = [
                        'type' => 'FOOTER',
                        'text' => $footerText
                    ];
                }
            }

            // 4. BUTTONS
            if (!empty($content['buttons']) && is_array($content['buttons'])) {
                $buttons = [];
                foreach (array_slice($content['buttons'], 0, 10) as $btn) {
                    $bType = $btn['type'] ?? 'quick_reply';
                    $bText = substr(trim($btn['text'] ?? 'Click'), 0, 25);
                    if ($bType === 'url') {
                        $url = $btn['url'] ?? 'https://whatsomni.io';
                        $btnObj = ['type' => 'URL', 'text' => $bText, 'url' => $url];
                        if (str_contains($url, '{{1}}')) {
                            $btnObj['example'] = ['https://whatsomni.io/sample'];
                        }
                        $buttons[] = $btnObj;
                    } elseif ($bType === 'phone') {
                        $buttons[] = [
                            'type' => 'PHONE_NUMBER',
                            'text' => $bText,
                            'phone_number' => substr($btn['phone_number'] ?? '+1234567890', 0, 20)
                        ];
                    } elseif ($bType === 'copy_code') {
                        $buttons[] = [
                            'type' => 'COPY_CODE',
                            'example' => substr($btn['coupon_code'] ?? ($btn['text'] ?? 'PROMO20'), 0, 15)
                        ];
                    } elseif ($bType === 'flow') {
                        $buttons[] = [
                            'type' => 'FLOW',
                            'text' => $bText,
                            'flow_id' => (string)($btn['flow_id'] ?? '1000000000'),
                            'flow_action' => $btn['flow_action'] ?? 'navigate',
                            'navigate_screen' => $btn['navigate_screen'] ?? 'START',
                        ];
                    } else {
                        $buttons[] = ['type' => 'QUICK_REPLY', 'text' => $bText];
                    }
                }
                if (!empty($buttons)) {
                    $components[] = [
                        'type' => 'BUTTONS',
                        'buttons' => $buttons
                    ];
                }
            }
        }

        return $components;
    }
}
