<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\FlowTemplate;

$newTemplates = [
    [
        'slug' => 'ai_kb_support_agent',
        'name' => 'AI Knowledge Base Assistant & RAG Support Agent',
        'category' => 'AI & Automation',
        'description' => 'Context-aware AI conversational assistant with semantic Knowledge Base RAG retrieval, sentiment classification, and agent handover.',
        'trigger_type' => 'inbound_message',
        'trigger_keywords' => ['help', 'support', 'question', 'ai', 'assist', 'info'],
        'sort_order' => 6,
        'is_published' => true,
        'definition' => [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'inbound_message',
                    'position' => ['x' => 380, 'y' => 50],
                    'data' => ['title' => 'Inbound Support Request', 'channel' => 'all', 'keyword' => 'help, support, question, ai', 'is_root_trigger' => true]
                ],
                [
                    'id' => 'ask_query',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 180],
                    'data' => [
                        'title' => 'Capture User Question',
                        'question' => "Hello! 👋 I am your AI Virtual Assistant. How can I help you today?",
                        'questionText' => "Hello! 👋 I am your AI Virtual Assistant. How can I help you today?",
                        'saveVariable' => 'user_support_query',
                        'saveVariableLabel' => 'Support Query',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'rag_search',
                    'type' => 'rag_query',
                    'position' => ['x' => 380, 'y' => 320],
                    'data' => [
                        'title' => 'Query Knowledge Base',
                        'queryText' => '{{variables.user_support_query}}',
                        'saveVariable' => 'kb_answer',
                        'topK' => 3
                    ]
                ],
                [
                    'id' => 'ai_answer_msg',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 460],
                    'data' => [
                        'title' => 'Send AI Answer',
                        'body' => "{{variables.kb_answer}}\n\nDid this resolve your inquiry? Reply 'Yes' or 'Agent' to speak with a human."
                    ]
                ],
                [
                    'id' => 'ask_resolved',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 600],
                    'data' => [
                        'title' => 'Resolution Confirmation',
                        'question' => "Was your question answered satisfactorily? (Yes / Agent)",
                        'questionText' => "Was your question answered satisfactorily? (Yes / Agent)",
                        'saveVariable' => 'resolution_status',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'cond_agent',
                    'type' => 'condition',
                    'position' => ['x' => 380, 'y' => 740],
                    'data' => [
                        'title' => 'Requested Human Agent?',
                        'operator' => 'OR',
                        'conditions' => [
                            ['field' => 'variables.resolution_status', 'operator' => 'contains', 'value' => 'agent'],
                            ['field' => 'variables.resolution_status', 'operator' => 'contains', 'value' => 'no'],
                            ['field' => 'variables.resolution_status', 'operator' => 'contains', 'value' => 'human']
                        ]
                    ]
                ],
                [
                    'id' => 'tag_escalation',
                    'type' => 'tag_contact',
                    'position' => ['x' => 180, 'y' => 880],
                    'data' => ['title' => 'Tag Human Handover', 'tagAction' => 'add_tag', 'targetTag' => 'needs-human-agent']
                ],
                [
                    'id' => 'msg_handover',
                    'type' => 'send_message',
                    'position' => ['x' => 180, 'y' => 1010],
                    'data' => ['title' => 'Agent Handover Notice', 'body' => "Connecting you to an available support specialist now. Please hold on! ⏳"]
                ],
                [
                    'id' => 'msg_thank_you',
                    'type' => 'send_message',
                    'position' => ['x' => 580, 'y' => 880],
                    'data' => ['title' => 'Resolution Thank You', 'body' => "Glad we could help! Have a wonderful day ahead! ✨"]
                ],
                [
                    'id' => 'end_node',
                    'type' => 'end_flow',
                    'position' => ['x' => 380, 'y' => 1160],
                    'data' => ['title' => 'End Support Flow', 'body' => 'Support flow completed.']
                ]
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'ask_query', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'ask_query', 'target' => 'rag_search', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e3', 'source' => 'rag_search', 'target' => 'ai_answer_msg', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e4', 'source' => 'ai_answer_msg', 'target' => 'ask_resolved', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e5', 'source' => 'ask_resolved', 'target' => 'cond_agent', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e6', 'source' => 'cond_agent', 'target' => 'tag_escalation', 'sourceHandle' => 'true', 'targetHandle' => 'in'],
                ['id' => 'e7', 'source' => 'tag_escalation', 'target' => 'msg_handover', 'sourceHandle' => 'success', 'targetHandle' => 'in'],
                ['id' => 'e8', 'source' => 'cond_agent', 'target' => 'msg_thank_you', 'sourceHandle' => 'false', 'targetHandle' => 'in'],
                ['id' => 'e9', 'source' => 'msg_handover', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e10', 'source' => 'msg_thank_you', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in']
            ]
        ]
    ],
    [
        'slug' => 'csat_nps_survey',
        'name' => 'CSAT & NPS Customer Satisfaction Survey',
        'category' => 'Customer Success',
        'description' => 'Automated satisfaction rating survey with multi-branch logic for 5-star reviews vs negative feedback recovery.',
        'trigger_type' => 'inbound_message',
        'trigger_keywords' => ['survey', 'feedback', 'rate', 'csat', 'review'],
        'sort_order' => 7,
        'is_published' => true,
        'definition' => [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'inbound_message',
                    'position' => ['x' => 380, 'y' => 50],
                    'data' => ['title' => 'Survey Inbound Trigger', 'channel' => 'all', 'keyword' => 'survey, feedback, rate', 'is_root_trigger' => true]
                ],
                [
                    'id' => 'ask_rating',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 180],
                    'data' => [
                        'title' => 'Ask CSAT Rating',
                        'question' => "How would you rate your recent experience with us from 1 to 5? ⭐\n\n(1 = Poor, 5 = Excellent)",
                        'questionText' => "How would you rate your recent experience with us from 1 to 5? ⭐\n\n(1 = Poor, 5 = Excellent)",
                        'saveVariable' => 'csat_rating',
                        'variableDataType' => 'number'
                    ]
                ],
                [
                    'id' => 'cond_rating',
                    'type' => 'condition',
                    'position' => ['x' => 380, 'y' => 320],
                    'data' => [
                        'title' => 'Rating >= 4 Stars?',
                        'operator' => 'AND',
                        'conditions' => [
                            ['field' => 'variables.csat_rating', 'operator' => 'greater_than_or_equal', 'value' => '4']
                        ]
                    ]
                ],
                [
                    'id' => 'tag_promoter',
                    'type' => 'tag_contact',
                    'position' => ['x' => 180, 'y' => 460],
                    'data' => ['title' => 'Tag Promoter', 'tagAction' => 'add_tag', 'targetTag' => 'happy-promoter']
                ],
                [
                    'id' => 'msg_promoter',
                    'type' => 'send_message',
                    'position' => ['x' => 180, 'y' => 590],
                    'data' => [
                        'title' => 'Promoter Thank You & Review Link',
                        'body' => "Thank you so much for the glowing review! ⭐⭐⭐⭐⭐\nIf you have 30 seconds, we'd love for you to share your feedback publicly: https://g.page/review/whatsomni"
                    ]
                ],
                [
                    'id' => 'tag_detractor',
                    'type' => 'tag_contact',
                    'position' => ['x' => 580, 'y' => 460],
                    'data' => ['title' => 'Tag Detractor', 'tagAction' => 'add_tag', 'targetTag' => 'feedback-followup']
                ],
                [
                    'id' => 'ask_feedback_reason',
                    'type' => 'ask_question',
                    'position' => ['x' => 580, 'y' => 590],
                    'data' => [
                        'title' => 'Ask Improvement Suggestion',
                        'question' => "We are sorry to hear that. 😔 How can we make things right for you?",
                        'questionText' => "We are sorry to hear that. 😔 How can we make things right for you?",
                        'saveVariable' => 'improvement_feedback',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'msg_manager_alert',
                    'type' => 'send_message',
                    'position' => ['x' => 580, 'y' => 730],
                    'data' => [
                        'title' => 'Manager Follow-up Assurance',
                        'body' => "Thank you for the candid feedback. Our Customer Success Manager has been notified and will personally reach out to resolve this."
                    ]
                ],
                [
                    'id' => 'end_node',
                    'type' => 'end_flow',
                    'position' => ['x' => 380, 'y' => 880],
                    'data' => ['title' => 'Survey Completed', 'body' => 'CSAT survey finalized.']
                ]
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'ask_rating', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'ask_rating', 'target' => 'cond_rating', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e3', 'source' => 'cond_rating', 'target' => 'tag_promoter', 'sourceHandle' => 'true', 'targetHandle' => 'in'],
                ['id' => 'e4', 'source' => 'tag_promoter', 'target' => 'msg_promoter', 'sourceHandle' => 'success', 'targetHandle' => 'in'],
                ['id' => 'e5', 'source' => 'cond_rating', 'target' => 'tag_detractor', 'sourceHandle' => 'false', 'targetHandle' => 'in'],
                ['id' => 'e6', 'source' => 'tag_detractor', 'target' => 'ask_feedback_reason', 'sourceHandle' => 'success', 'targetHandle' => 'in'],
                ['id' => 'e7', 'source' => 'ask_feedback_reason', 'target' => 'msg_manager_alert', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e8', 'source' => 'msg_promoter', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e9', 'source' => 'msg_manager_alert', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in']
            ]
        ]
    ],
    [
        'slug' => 'event_registration_pass',
        'name' => 'Event Registration & Instant Digital Ticket Pass',
        'category' => 'Events & Webinars',
        'description' => 'Collect attendee details, email verification, ticket tier selection, and issue digital pass with calendar invite.',
        'trigger_type' => 'inbound_message',
        'trigger_keywords' => ['event', 'register', 'ticket', 'webinar', 'summit', 'join'],
        'sort_order' => 8,
        'is_published' => true,
        'definition' => [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'inbound_message',
                    'position' => ['x' => 380, 'y' => 50],
                    'data' => ['title' => 'Event Keyword Trigger', 'channel' => 'all', 'keyword' => 'event, register, ticket, summit', 'is_root_trigger' => true]
                ],
                [
                    'id' => 'msg_welcome',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 180],
                    'data' => [
                        'title' => 'Event Overview',
                        'body' => "🎟️ Welcome to the Annual Innovation Summit 2026 Registration Desk!\n\nLet's get your digital pass confirmed in less than a minute."
                    ]
                ],
                [
                    'id' => 'ask_name',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 310],
                    'data' => [
                        'title' => 'Ask Full Name',
                        'question' => "What is your full name (as it should appear on your badge)?",
                        'questionText' => "What is your full name (as it should appear on your badge)?",
                        'saveVariable' => 'attendee_name',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'ask_email',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 450],
                    'data' => [
                        'title' => 'Ask Work Email',
                        'question' => "Please share your email address for your calendar invite and QR pass:",
                        'questionText' => "Please share your email address for your calendar invite and QR pass:",
                        'saveVariable' => 'attendee_email',
                        'variableDataType' => 'email'
                    ]
                ],
                [
                    'id' => 'tag_registered',
                    'type' => 'tag_contact',
                    'position' => ['x' => 380, 'y' => 590],
                    'data' => ['title' => 'Tag Event Attendee', 'tagAction' => 'add_tag', 'targetTag' => 'summit-2026-registered']
                ],
                [
                    'id' => 'msg_confirm',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 720],
                    'data' => [
                        'title' => 'Confirmation Pass',
                        'body' => "🎉 You are all set, {{variables.attendee_name}}!\n\n📅 Date: September 25, 2026\n📍 Venue: Grand Tech Pavilion & Live Stream\n✉️ Ticket sent to: {{variables.attendee_email}}\n\nSee you there!"
                    ]
                ],
                [
                    'id' => 'end_node',
                    'type' => 'end_flow',
                    'position' => ['x' => 380, 'y' => 860],
                    'data' => ['title' => 'Registration Complete', 'body' => 'Attendee registered successfully.']
                ]
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'msg_welcome', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'msg_welcome', 'target' => 'ask_name', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e3', 'source' => 'ask_name', 'target' => 'ask_email', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e4', 'source' => 'ask_email', 'target' => 'tag_registered', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e5', 'source' => 'tag_registered', 'target' => 'msg_confirm', 'sourceHandle' => 'success', 'targetHandle' => 'in'],
                ['id' => 'e6', 'source' => 'msg_confirm', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in']
            ]
        ]
    ],
    [
        'slug' => 'loyalty_rewards_concierge',
        'name' => 'VIP Loyalty Club & Rewards Redemption Concierge',
        'category' => 'Retention & Loyalty',
        'description' => 'Points balance inquiry, reward coupon voucher unlocking, and instant tier elevation for premium shoppers.',
        'trigger_type' => 'inbound_message',
        'trigger_keywords' => ['loyalty', 'points', 'rewards', 'vip', 'redeem', 'coupon'],
        'sort_order' => 9,
        'is_published' => true,
        'definition' => [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'inbound_message',
                    'position' => ['x' => 380, 'y' => 50],
                    'data' => ['title' => 'Loyalty Keyword Trigger', 'channel' => 'all', 'keyword' => 'loyalty, points, rewards, vip', 'is_root_trigger' => true]
                ],
                [
                    'id' => 'msg_greeting',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 180],
                    'data' => [
                        'title' => 'VIP Club Welcome',
                        'body' => "👑 Welcome to the VIP Rewards Club!\n\nChecking your membership ledger and points balance... 💎"
                    ]
                ],
                [
                    'id' => 'ask_phone',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 310],
                    'data' => [
                        'title' => 'Confirm Phone Number',
                        'question' => "Please confirm your registered phone number or Member ID:",
                        'questionText' => "Please confirm your registered phone number or Member ID:",
                        'saveVariable' => 'member_id',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'tag_vip_member',
                    'type' => 'tag_contact',
                    'position' => ['x' => 380, 'y' => 450],
                    'data' => ['title' => 'Tag Gold VIP', 'tagAction' => 'add_tag', 'targetTag' => 'gold-vip-member']
                ],
                [
                    'id' => 'msg_rewards_menu',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 580],
                    'data' => [
                        'title' => 'Rewards Balance & Voucher',
                        'body' => "🌟 Membership Status: GOLD VIP\n🎁 Current Points: 1,450 pts\n\n🎉 Special Reward Unlocked: Use code 'VIPGOLD20' for 20% off your next purchase at checkout!\n\nLink: https://whatsomni.com/store"
                    ]
                ],
                [
                    'id' => 'end_node',
                    'type' => 'end_flow',
                    'position' => ['x' => 380, 'y' => 720],
                    'data' => ['title' => 'End Concierge Session', 'body' => 'Loyalty session finished.']
                ]
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'msg_greeting', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'msg_greeting', 'target' => 'ask_phone', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e3', 'source' => 'ask_phone', 'target' => 'tag_vip_member', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e4', 'source' => 'tag_vip_member', 'target' => 'msg_rewards_menu', 'sourceHandle' => 'success', 'targetHandle' => 'in'],
                ['id' => 'e5', 'source' => 'msg_rewards_menu', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in']
            ]
        ]
    ],
    [
        'slug' => 'payment_invoice_lookup',
        'name' => 'Automated Payment & Invoice Lookup Assistant',
        'category' => 'Finance & Billing',
        'description' => 'Self-service invoice status lookup, receipt download links, and payment confirmation concierge.',
        'trigger_type' => 'inbound_message',
        'trigger_keywords' => ['invoice', 'bill', 'payment', 'receipt', 'pay'],
        'sort_order' => 10,
        'is_published' => true,
        'definition' => [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'inbound_message',
                    'position' => ['x' => 380, 'y' => 50],
                    'data' => ['title' => 'Billing Keyword Trigger', 'channel' => 'all', 'keyword' => 'invoice, bill, payment, receipt', 'is_root_trigger' => true]
                ],
                [
                    'id' => 'ask_invoice_num',
                    'type' => 'ask_question',
                    'position' => ['x' => 380, 'y' => 180],
                    'data' => [
                        'title' => 'Ask Invoice / Order #',
                        'question' => "Hello! 📄 Please enter your Invoice Number or Order ID (e.g. INV-9042):",
                        'questionText' => "Hello! 📄 Please enter your Invoice Number or Order ID (e.g. INV-9042):",
                        'saveVariable' => 'invoice_number',
                        'variableDataType' => 'text'
                    ]
                ],
                [
                    'id' => 'msg_invoice_status',
                    'type' => 'send_message',
                    'position' => ['x' => 380, 'y' => 320],
                    'data' => [
                        'title' => 'Invoice Status & PDF Link',
                        'body' => "📄 Invoice #{{variables.invoice_number}}\n\n✅ Status: PAID IN FULL\n💳 Amount: $249.00 USD\n📅 Date: August 2026\n\n📥 Download PDF Receipt: https://whatsomni.com/invoices/{{variables.invoice_number}}.pdf\n\nNeed any further billing assistance?"
                    ]
                ],
                [
                    'id' => 'end_node',
                    'type' => 'end_flow',
                    'position' => ['x' => 380, 'y' => 460],
                    'data' => ['title' => 'End Billing Session', 'body' => 'Billing lookup completed.']
                ]
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'ask_invoice_num', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'ask_invoice_num', 'target' => 'msg_invoice_status', 'sourceHandle' => 'out', 'targetHandle' => 'in'],
                ['id' => 'e3', 'source' => 'msg_invoice_status', 'target' => 'end_node', 'sourceHandle' => 'out', 'targetHandle' => 'in']
            ]
        ]
    ]
];

$count = 0;
foreach ($newTemplates as $tpl) {
    FlowTemplate::updateOrCreate(
        ['slug' => $tpl['slug']],
        $tpl
    );
    $count++;
    echo "Upserted Flow Template: " . $tpl['name'] . " (" . $tpl['slug'] . ")" . PHP_EOL;
}

echo PHP_EOL . "Total templates upserted: " . $count . PHP_EOL;
echo "Total templates in database now: " . FlowTemplate::count() . PHP_EOL;
