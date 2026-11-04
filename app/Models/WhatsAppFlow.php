<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class WhatsAppFlow extends Model
{
    use HasFactory, BelongsToTenant, SoftDeletes;

    protected $table = 'whatsapp_flows';

    protected $fillable = [
        'tenant_id',
        'channel_connection_id',
        'created_by',
        'name',
        'description',
        'meta_flow_id',
        'status', // DRAFT, SUBMITTED, PUBLISHED, DEPRECATED, BLOCKED, REJECTED
        'categories',
        'flow_json',
        'ui_schema',
        'endpoint_uri',
        'preview_url',
        'is_active',
        'sync_status',
        'sync_error_message',
        'submissions_count',
        'last_synced_at',
    ];

    protected $casts = [
        'categories' => 'array',
        'flow_json' => 'array',
        'ui_schema' => 'array',
        'is_active' => 'boolean',
        'submissions_count' => 'integer',
        'last_synced_at' => 'datetime',
    ];

    /**
     * Get the tenant that owns the WhatsApp Flow.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the bound WhatsApp Channel Connection.
     */
    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    /**
     * Get the user who created this Flow.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get all submissions for this Flow.
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(WhatsAppFlowSubmission::class, 'whatsapp_flow_id');
    }

    /**
     * Check if flow is approved & published on Meta.
     */
    public function isPublished(): bool
    {
        return strtoupper($this->status) === 'PUBLISHED';
    }

    /**
     * Scope for active published flows.
     */
    public function scopePublished($query)
    {
        return $query->where('status', 'PUBLISHED')->where('is_active', true);
    }

    /**
     * Sanitize string strictly according to Meta WhatsApp Flow character constraints.
     */
    public static function sanitizeMetaString(?string $str, int $maxLength, string $default = ''): string
    {
        $clean = trim((string)$str);
        if ($clean === '') {
            $clean = $default;
        }
        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    /**
     * Build standard Meta Flow JSON (v6.0) from simple visual screens array, strictly enforcing Meta limits.
     */
    public static function buildMetaFlowJsonFromUiSchema(string $name, ?string $description, array $screens): array
    {
        $metaScreens = [];

        foreach ($screens as $idx => $screen) {
            $rawScreenId = !empty($screen['id']) ? $screen['id'] : ('SCREEN_' . ($idx + 1));
            $screenId = strtoupper(substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawScreenId), 0, 50)) ?: ('SCREEN_' . ($idx + 1));
            $isTerminal = ($idx === count($screens) - 1);
            $children = [];

            // Meta Screen Title (Strict Max 80 Characters)
            $rawScreenTitle = !empty($screen['title']) ? $screen['title'] : $name;
            $screenTitle = self::sanitizeMetaString($rawScreenTitle, 80, 'WhatsApp Form');

            // TextHeading Component (Strict Max 80 Characters)
            $children[] = [
                'type' => 'TextHeading',
                'text' => $screenTitle,
            ];

            // Subtitle / Intro Component
            // Note: Meta TextSubheading has a strict 80-character limit.
            // If text exceeds 80 characters, we safely output TextBody (which allows up to 4,096 chars).
            if (!empty($screen['subtitle'])) {
                $sub = trim((string)$screen['subtitle']);
                if (mb_strlen($sub, 'UTF-8') > 80) {
                    $children[] = [
                        'type' => 'TextBody',
                        'text' => self::sanitizeMetaString($sub, 4096),
                    ];
                } else {
                    $children[] = [
                        'type' => 'TextSubheading',
                        'text' => self::sanitizeMetaString($sub, 80),
                    ];
                }
            } elseif ($idx === 0 && !empty($description)) {
                $children[] = [
                    'type' => 'TextBody',
                    'text' => self::sanitizeMetaString($description, 4096),
                ];
            }

            // Input Fields
            foreach ($screen['fields'] ?? [] as $f) {
                $fieldType = $f['type'] ?? 'TextInput';
                $rawFieldId = !empty($f['id']) ? $f['id'] : ('field_' . uniqid());
                $fieldId = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawFieldId), 0, 50) ?: ('field_' . uniqid());
                $rawLabel = $f['label'] ?? 'Field Label';
                $required = !empty($f['required']);
                $placeholder = !empty($f['placeholder']) ? self::sanitizeMetaString($f['placeholder'], 80) : null;

                // If label exceeds 80 characters, insert full text into TextBody and keep label <= 80 chars
                $fieldLabel = self::sanitizeMetaString($rawLabel, 80, 'Field');
                if (mb_strlen(trim((string)$rawLabel), 'UTF-8') > 80) {
                    $children[] = [
                        'type' => 'TextBody',
                        'text' => self::sanitizeMetaString($rawLabel, 4096),
                    ];
                }

                if ($fieldType === 'TextInput') {
                    $inputType = in_array($f['input_type'] ?? 'text', ['text', 'number', 'email', 'password', 'phone']) 
                        ? $f['input_type'] 
                        : 'text';

                    $fieldData = [
                        'type' => 'TextInput',
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                        'input-type' => $inputType,
                    ];
                    if ($placeholder) {
                        $fieldData['helper-text'] = $placeholder;
                    }
                    $children[] = $fieldData;

                } elseif ($fieldType === 'TextArea') {
                    $fieldData = [
                        'type' => 'TextArea',
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                    ];
                    if ($placeholder) {
                        $fieldData['helper-text'] = $placeholder;
                    }
                    $children[] = $fieldData;

                } elseif ($fieldType === 'Dropdown' || $fieldType === 'RadioButtonsGroup' || $fieldType === 'CheckboxGroup') {
                    $options = [];
                    foreach ($f['options'] ?? [] as $optIdx => $opt) {
                        $optRawId = !empty($opt['id']) ? (string)$opt['id'] : ('opt_' . ($optIdx + 1));
                        $optId = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $optRawId), 0, 50) ?: ('opt_' . ($optIdx + 1));
                        $optTitle = self::sanitizeMetaString($opt['title'] ?? 'Option', 80, 'Option');
                        $options[] = [
                            'id' => $optId,
                            'title' => $optTitle,
                        ];
                    }
                    if (empty($options)) {
                        $options[] = ['id' => 'option_1', 'title' => 'Default Option'];
                    }

                    $children[] = [
                        'type' => $fieldType,
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                        'data-source' => $options,
                    ];

                } elseif ($fieldType === 'Rating') {
                    // Rating converted to RadioButtonsGroup for 100% Meta JSON compatibility
                    $options = [
                        ['id' => '5', 'title' => '⭐⭐⭐⭐⭐ Excellent (5/5)'],
                        ['id' => '4', 'title' => '⭐⭐⭐⭐ Good (4/5)'],
                        ['id' => '3', 'title' => '⭐⭐⭐ Average (3/5)'],
                        ['id' => '2', 'title' => '⭐⭐ Fair (2/5)'],
                        ['id' => '1', 'title' => '⭐ Poor (1/5)'],
                    ];
                    $children[] = [
                        'type' => 'RadioButtonsGroup',
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                        'data-source' => $options,
                    ];

                } elseif ($fieldType === 'DatePicker') {
                    $fieldData = [
                        'type' => 'DatePicker',
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                    ];
                    if ($placeholder) {
                        $fieldData['helper-text'] = $placeholder;
                    }
                    $children[] = $fieldData;

                } elseif ($fieldType === 'OptIn') {
                    $children[] = [
                        'type' => 'OptIn',
                        'name' => $fieldId,
                        'label' => $fieldLabel,
                        'required' => $required,
                    ];
                }
            }

            // Footer (Meta Strict: label <= 30 Characters)
            $nextScreenRawId = !$isTerminal && isset($screens[$idx + 1]) 
                ? ($screens[$idx + 1]['id'] ?? ('SCREEN_' . ($idx + 2))) 
                : null;
            $nextScreenId = $nextScreenRawId 
                ? strtoupper(substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $nextScreenRawId), 0, 50)) 
                : null;

            $footerLabel = self::sanitizeMetaString($isTerminal ? 'Submit' : 'Continue', 30, 'Submit');

            $children[] = [
                'type' => 'Footer',
                'label' => $footerLabel,
                'on-click-action' => $isTerminal ? [
                    'name' => 'complete',
                    'payload' => (object)[]
                ] : [
                    'name' => 'navigate',
                    'next' => [
                        'type' => 'screen',
                        'name' => $nextScreenId
                    ],
                    'payload' => (object)[]
                ]
            ];

            $metaScreens[] = [
                'id' => $screenId,
                'title' => $screenTitle,
                'data' => (object)[],
                'terminal' => $isTerminal,
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => $children,
                ]
            ];
        }

        return [
            'version' => '6.0',
            'screens' => $metaScreens,
        ];
    }

    /**
     * Recursively sanitize any Flow JSON payload against all Meta schema constraints.
     */
    public static function sanitizeMetaFlowJson(array $flowJson): array
    {
        $version = $flowJson['version'] ?? '6.0';
        $screens = $flowJson['screens'] ?? [];
        $sanitizedScreens = [];

        foreach ($screens as $idx => $screen) {
            $rawScreenId = !empty($screen['id']) ? $screen['id'] : ('SCREEN_' . ($idx + 1));
            $screenId = strtoupper(substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawScreenId), 0, 50)) ?: ('SCREEN_' . ($idx + 1));
            $title = self::sanitizeMetaString($screen['title'] ?? 'Form Screen', 80, 'Form Screen');
            $terminal = !empty($screen['terminal']);
            $children = $screen['layout']['children'] ?? [];
            $sanitizedChildren = [];

            foreach ($children as $c) {
                $type = $c['type'] ?? 'TextBody';

                if ($type === 'TextHeading') {
                    $sanitizedChildren[] = [
                        'type' => 'TextHeading',
                        'text' => self::sanitizeMetaString($c['text'] ?? 'Heading', 80, 'Heading'),
                    ];
                } elseif ($type === 'TextSubheading') {
                    $sub = trim((string)($c['text'] ?? ''));
                    if (mb_strlen($sub, 'UTF-8') > 80) {
                        $sanitizedChildren[] = [
                            'type' => 'TextBody',
                            'text' => self::sanitizeMetaString($sub, 4096),
                        ];
                    } else {
                        $sanitizedChildren[] = [
                            'type' => 'TextSubheading',
                            'text' => self::sanitizeMetaString($sub, 80, 'Subheading'),
                        ];
                    }
                } elseif ($type === 'TextBody') {
                    $sanitizedChildren[] = [
                        'type' => 'TextBody',
                        'text' => self::sanitizeMetaString($c['text'] ?? '', 4096),
                    ];
                } elseif ($type === 'TextCaption') {
                    $sanitizedChildren[] = [
                        'type' => 'TextCaption',
                        'text' => self::sanitizeMetaString($c['text'] ?? '', 80),
                    ];
                } elseif ($type === 'Footer') {
                    $btnLabel = self::sanitizeMetaString($c['label'] ?? ($terminal ? 'Submit' : 'Continue'), 30, 'Submit');
                    $onClick = $c['on-click-action'] ?? [];
                    if ($terminal) {
                        $onClick = [
                            'name' => 'complete',
                            'payload' => (object)[],
                        ];
                    }
                    $sanitizedChildren[] = [
                        'type' => 'Footer',
                        'label' => $btnLabel,
                        'on-click-action' => $onClick,
                    ];
                } elseif (in_array($type, ['TextInput', 'TextArea', 'DatePicker', 'OptIn'])) {
                    $rawName = !empty($c['name']) ? $c['name'] : ('field_' . uniqid());
                    $fieldName = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawName), 0, 50) ?: ('field_' . uniqid());
                    $rawLabel = $c['label'] ?? 'Field';
                    
                    if (mb_strlen(trim((string)$rawLabel), 'UTF-8') > 80) {
                        $sanitizedChildren[] = [
                            'type' => 'TextBody',
                            'text' => self::sanitizeMetaString($rawLabel, 4096),
                        ];
                    }

                    $child = [
                        'type' => $type,
                        'name' => $fieldName,
                        'label' => self::sanitizeMetaString($rawLabel, 80, 'Field'),
                        'required' => !empty($c['required']),
                    ];
                    if (!empty($c['helper-text'])) {
                        $child['helper-text'] = self::sanitizeMetaString($c['helper-text'], 80);
                    }
                    if ($type === 'TextInput' && !empty($c['input-type'])) {
                        $child['input-type'] = in_array($c['input-type'], ['text', 'number', 'email', 'password', 'phone']) ? $c['input-type'] : 'text';
                    }
                    $sanitizedChildren[] = $child;
                } elseif (in_array($type, ['Dropdown', 'RadioButtonsGroup', 'CheckboxGroup'])) {
                    $rawName = !empty($c['name']) ? $c['name'] : ('field_' . uniqid());
                    $fieldName = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawName), 0, 50) ?: ('field_' . uniqid());
                    $rawLabel = $c['label'] ?? 'Select Option';

                    if (mb_strlen(trim((string)$rawLabel), 'UTF-8') > 80) {
                        $sanitizedChildren[] = [
                            'type' => 'TextBody',
                            'text' => self::sanitizeMetaString($rawLabel, 4096),
                        ];
                    }

                    $dataSource = [];
                    foreach ($c['data-source'] ?? [] as $optIdx => $opt) {
                        $optRawId = !empty($opt['id']) ? (string)$opt['id'] : ('opt_' . ($optIdx + 1));
                        $optId = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', $optRawId), 0, 50) ?: ('opt_' . ($optIdx + 1));
                        $optTitle = self::sanitizeMetaString($opt['title'] ?? 'Option', 80, 'Option');
                        $dataSource[] = [
                            'id' => $optId,
                            'title' => $optTitle,
                        ];
                    }
                    if (empty($dataSource)) {
                        $dataSource[] = ['id' => 'option_1', 'title' => 'Default Option'];
                    }

                    $sanitizedChildren[] = [
                        'type' => $type,
                        'name' => $fieldName,
                        'label' => self::sanitizeMetaString($rawLabel, 80, 'Select Option'),
                        'required' => !empty($c['required']),
                        'data-source' => $dataSource,
                    ];
                } else {
                    $sanitizedChildren[] = $c;
                }
            }

            $sanitizedScreens[] = [
                'id' => $screenId,
                'title' => $title,
                'data' => (object)[],
                'terminal' => $terminal,
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => $sanitizedChildren,
                ]
            ];
        }

        return [
            'version' => $version,
            'screens' => $sanitizedScreens,
        ];
    }

    /**
     * Generate Meta Flow JSON specification strictly following Meta guidelines.
     */
    public function toMetaFlowJson(): array
    {
        if (!empty($this->flow_json)) {
            return self::sanitizeMetaFlowJson($this->flow_json);
        }

        if (!empty($this->ui_schema['screens']) && is_array($this->ui_schema['screens'])) {
            return self::buildMetaFlowJsonFromUiSchema(
                $this->name,
                $this->description,
                $this->ui_schema['screens']
            );
        }

        // Return a clean default Meta Flow JSON (version 6.0) with strict 80-char limits
        $title = self::sanitizeMetaString($this->name, 80, 'WhatsApp Form');
        return [
            'version' => '6.0',
            'screens' => [
                [
                    'id' => 'SCREEN_ONE',
                    'title' => $title,
                    'data' => (object)[],
                    'terminal' => true,
                    'layout' => [
                        'type' => 'SingleColumnLayout',
                        'children' => [
                            [
                                'type' => 'TextHeading',
                                'text' => $title,
                            ],
                            [
                                'type' => 'TextBody',
                                'text' => self::sanitizeMetaString($this->description ?: 'Please fill out the information below.', 4096),
                            ],
                            [
                                'type' => 'Footer',
                                'label' => 'Submit',
                                'on-click-action' => [
                                    'name' => 'complete',
                                    'payload' => (object)[]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ];
    }
}
