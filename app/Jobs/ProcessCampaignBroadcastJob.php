<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\CampaignDispatch;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Jobs\SendCampaignMessageJob;
use App\Jobs\FinalizeCampaignJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Exception;

class ProcessCampaignBroadcastJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $campaignId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $campaignId)
    {
        $this->campaignId = $campaignId;
    }

    /**
     * Execute the coordinator job.
     */
    public function handle(): void
    {
        $campaign = Campaign::find($this->campaignId);
        if (!$campaign) {
            Log::error("ProcessCampaignBroadcastJob: Campaign ID {$this->campaignId} not found.");
            return;
        }

        if (in_array($campaign->status, ['completed', 'cancelled', 'failed'])) {
            Log::info("ProcessCampaignBroadcastJob: Campaign ID {$this->campaignId} is already {$campaign->status}. Exiting.");
            return;
        }

        $campaign->update(['status' => 'sending']);

        try {
            // 1. Resolve targeted contacts list
            $query = Contact::where('tenant_id', $campaign->tenant_id);
            $filter = $campaign->audience_filter;

            if (isset($filter['type'])) {
                if ($filter['type'] === 'lifecycle_stage' && !empty($filter['value'])) {
                    $query->where('lifecycle_stage', $filter['value']);
                } elseif ($filter['type'] === 'tags' && !empty($filter['value'])) {
                    $query->whereJsonContains('tags', $filter['value']);
                } elseif ($filter['type'] === 'contacts' && !empty($filter['value'])) {
                    $ids = is_array($filter['value']) ? $filter['value'] : explode(',', $filter['value']);
                    $query->whereIn('id', array_map('intval', $ids));
                }
            }

            $allContacts = $query->get();

            if ($allContacts->isEmpty()) {
                $campaign->update([
                    'status' => 'completed',
                    'total_contacts' => 0,
                    'error_log' => 'No contacts matched the audience filter segment.',
                ]);
                return;
            }

            $campaign->update(['total_contacts' => $allContacts->count()]);

            $isOmnichannel = (bool)$campaign->is_omnichannel;

            // 2. Resolve target channel connection(s)
            /** @var \Illuminate\Support\Collection<int, ChannelConnection> $targetConnections */
            if ($isOmnichannel) {
                $connQuery = ChannelConnection::where('tenant_id', $campaign->tenant_id)
                    ->where('status', 'connected')
                    ->whereNotIn('channel_type', ['tiktok', 'linkedin']);

                if (!empty($campaign->target_channels) && is_array($campaign->target_channels)) {
                    $connQuery->whereIn('channel_type', $campaign->target_channels);
                }

                $targetConnections = $connQuery->get();

                if ($targetConnections->isEmpty()) {
                    $campaign->update([
                        'status' => 'failed',
                        'error_log' => 'No active connected channels found for omnichannel campaign broadcast.',
                    ]);
                    return;
                }
            } else {
                $singleConnection = ChannelConnection::where('tenant_id', $campaign->tenant_id)
                    ->findOrFail($campaign->channel_connection_id);

                if (in_array($singleConnection->channel_type, ['tiktok', 'linkedin'])) {
                    $campaign->update([
                        'status' => 'failed',
                        'error_log' => "{$singleConnection->channel_type} channel is not supported for bulk campaigns.",
                    ]);
                    return;
                }

                $targetConnections = collect([$singleConnection]);
            }

            // 3. Track delays per channel connection
            $channelDelays = [];
            $channelConsecutive = [];
            foreach ($targetConnections as $conn) {
                $channelDelays[$conn->id] = 0.0;
                $channelConsecutive[$conn->id] = 0;
            }

            $dispatchesToSchedule = [];

            // 4. Resolve already dispatched items for deduplication & resume
            $existingDispatches = CampaignDispatch::where('campaign_id', $campaign->id)
                ->whereIn('status', ['sent', 'delivered', 'read', 'replied'])
                ->get(['contact_id', 'channel_connection_id']);

            $dispatchedLookup = [];
            foreach ($existingDispatches as $ed) {
                $dispatchedLookup[$ed->contact_id . '_' . ($ed->channel_connection_id ?: 0)] = true;
            }

            foreach ($allContacts as $contact) {
                $optOuts = $contact->opted_out_channels ?: [];
                $contactMatchedChannel = false;

                foreach ($targetConnections as $conn) {
                    $cType = $conn->channel_type;
                    $lookupKey = $contact->id . '_' . $conn->id;

                    if (isset($dispatchedLookup[$lookupKey])) {
                        // Already sent on this connection
                        $contactMatchedChannel = true;
                        continue;
                    }

                    // Check opt-out
                    if (in_array($cType, $optOuts) || ($cType === 'whatsapp_cloud' && in_array('whatsapp', $optOuts))) {
                        continue;
                    }

                    // Validate contact address compatibility for this channel
                    $isCompatible = false;
                    $destError = null;

                    if ($cType === 'email') {
                        if (!empty($contact->email) && filter_var($contact->email, FILTER_VALIDATE_EMAIL)) {
                            $isCompatible = true;
                        } else {
                            $destError = 'No valid email address configured.';
                        }
                    } elseif (in_array($cType, ['messenger', 'instagram'])) {
                        $conv = \App\Models\Conversation::where('tenant_id', $campaign->tenant_id)
                            ->where('channel_connection_id', $conn->id)
                            ->where('contact_id', $contact->id)
                            ->first();
                        if ($conv && !empty($conv->external_chat_id)) {
                            $isCompatible = true;
                        } else {
                            $channelName = $cType === 'messenger' ? 'Facebook Messenger' : 'Instagram';
                            $destError = "{$channelName} requires an initiated conversation to obtain a Scoped ID.";
                        }
                    } elseif ($cType === 'telegram') {
                        $conv = \App\Models\Conversation::where('tenant_id', $campaign->tenant_id)
                            ->where('channel_connection_id', $conn->id)
                            ->where('contact_id', $contact->id)
                            ->first();
                        $tgId = ($conv && preg_match('/^[0-9]+$/', (string)$conv->external_chat_id))
                            ? $conv->external_chat_id
                            : (preg_match('/^[0-9]+$/', preg_replace('/[^0-9]/', '', (string)$contact->phone)) ? preg_replace('/[^0-9]/', '', (string)$contact->phone) : null);
                        if ($tgId) {
                            $isCompatible = true;
                        } else {
                            $destError = 'Telegram Bot requires contact to initiate a conversation first.';
                        }
                    } else {
                        // WhatsApp (Cloud & Baileys), SMS
                        $digits = preg_replace('/[^0-9]/', '', (string)$contact->phone);
                        if (!empty($digits) && strlen($digits) >= 6) {
                            $isCompatible = true;
                        } else {
                            $destError = 'No valid phone number configured.';
                        }
                    }

                    if (!$isCompatible) {
                        // If single channel, record failed dispatch immediately
                        if (!$isOmnichannel) {
                            CampaignDispatch::updateOrCreate(
                                [
                                    'campaign_id' => $campaign->id,
                                    'contact_id' => $contact->id,
                                    'channel_connection_id' => $conn->id,
                                ],
                                [
                                    'channel_type' => $cType,
                                    'status' => 'failed',
                                    'error_message' => $destError,
                                ]
                            );
                            $campaign->increment('failed_count');
                        }
                        continue;
                    }

                    $contactMatchedChannel = true;

                    // Calculate channel anti-ban pacing & stagger
                    $currentDelay = $channelDelays[$conn->id];

                    if ($cType === 'whatsapp_baileys') {
                        $jitter = rand(4, 8);
                        $channelDelays[$conn->id] += $jitter;
                        $channelConsecutive[$conn->id]++;
                        if ($channelConsecutive[$conn->id] % 25 === 0) {
                            $channelDelays[$conn->id] += 45;
                        }
                    } elseif (in_array($cType, ['whatsapp', 'whatsapp_cloud', 'whatsapp_cloud_api'])) {
                        $channelDelays[$conn->id] += 0.2;
                    } elseif ($cType === 'sms') {
                        $channelDelays[$conn->id] += 1.2;
                    } elseif ($cType === 'telegram') {
                        $channelDelays[$conn->id] += 1.2;
                    } elseif ($cType === 'email') {
                        $channelDelays[$conn->id] += 0.5;
                    } else {
                        $channelDelays[$conn->id] += 1.0;
                    }

                    // Create or find CampaignDispatch record
                    $dispatch = CampaignDispatch::updateOrCreate(
                        [
                            'campaign_id' => $campaign->id,
                            'contact_id' => $contact->id,
                            'channel_connection_id' => $conn->id,
                        ],
                        [
                            'channel_type' => $cType,
                            'status' => 'queued',
                            'error_message' => null,
                        ]
                    );

                    $dispatchesToSchedule[] = [
                        'contact_id' => $contact->id,
                        'dispatch_id' => $dispatch->id,
                        'channel_connection_id' => $conn->id,
                        'delay' => $currentDelay,
                    ];
                }

                // If omnichannel and contact couldn't match ANY connected channel
                if ($isOmnichannel && !$contactMatchedChannel) {
                    CampaignDispatch::updateOrCreate(
                        [
                            'campaign_id' => $campaign->id,
                            'contact_id' => $contact->id,
                            'channel_connection_id' => null,
                        ],
                        [
                            'channel_type' => 'omnichannel',
                            'status' => 'failed',
                            'error_message' => 'Contact has no reachable address or active conversation for any connected channel.',
                        ]
                    );
                    $campaign->increment('failed_count');
                }
            }

            if (empty($dispatchesToSchedule)) {
                Log::info("ProcessCampaignBroadcastJob: All contacts for Campaign ID {$campaign->id} failed pre-checks or were opted out.");
                $campaign->update(['status' => 'completed']);
                $campaign->recalculateStats();
                return;
            }

            // Dispatch individual granular workers with calculated queue delay timestamp
            foreach ($dispatchesToSchedule as $item) {
                $job = new SendCampaignMessageJob(
                    $campaign->id,
                    $item['contact_id'],
                    $item['dispatch_id'],
                    $item['channel_connection_id']
                );
                if ($item['delay'] > 0) {
                    $job->delay(now()->addSeconds(round($item['delay'])));
                }
                dispatch($job);
            }

            // Watchdog finalizer scheduled after maximum channel span
            $maxDelay = count($channelDelays) ? max($channelDelays) : 0;
            $watchdogDelay = max(10, round($maxDelay) + 30);
            dispatch((new FinalizeCampaignJob($campaign->id))->delay(now()->addSeconds($watchdogDelay)));

            Log::info("ProcessCampaignBroadcastJob: Dispatched Campaign ID {$campaign->id} with " . count($dispatchesToSchedule) . " queued messages.");

        } catch (Exception $e) {
            Log::error("ProcessCampaignBroadcastJob failed for campaign ID {$this->campaignId}: " . $e->getMessage());
            $campaign->update([
                'status' => 'failed',
                'error_log' => $e->getMessage(),
            ]);
        }
    }
}
