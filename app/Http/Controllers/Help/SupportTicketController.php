<?php

namespace App\Http\Controllers\Help;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\AdminNotification;
use App\Events\AdminNotificationBroadcastEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SupportTicketController extends Controller
{
    /**
     * Resolve the active tenant ID for the current request.
     */
    protected function resolveTenantId(Request $request): ?int
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }

        if (app()->bound('tenant') && app('tenant')) {
            return (int) app('tenant')->id;
        }

        if (!empty($user->tenant_id)) {
            return (int) $user->tenant_id;
        }

        if ($user->tenant) {
            return (int) $user->tenant->id;
        }

        $ownedTenant = \App\Models\Tenant::where('owner_id', $user->id)->first();
        if ($ownedTenant) {
            return (int) $ownedTenant->id;
        }

        return null;
    }

    /**
     * Display a listing of the tenant's support tickets with optional filtering.
     */
    public function index(Request $request)
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'No active workspace found.'], 400);
        }

        $query = SupportTicket::where('tenant_id', $tenantId)
            ->with(['user:id,first_name,last_name,email'])
            ->orderBy('updated_at', 'desc');

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', strtolower($request->status));
        }

        if ($request->filled('priority') && $request->priority !== 'all') {
            $query->where('priority', strtolower($request->priority));
        }

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('type', strtolower($request->type));
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('id', $search);
            });
        }

        $tickets = $query->paginate(15);

        return response()->json([
            'tickets' => $tickets,
        ]);
    }

    /**
     * Store a newly created support ticket in storage.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'Unable to determine tenant workspace for ticket registration.'], 400);
        }

        $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'priority' => ['nullable', 'string', 'in:low,medium,high,Low,Medium,High'],
            'type' => ['nullable', 'string', 'in:billing,technical,general,feedback,billing_invoice,technical_issue,general_inquiry,feature_request'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:jpeg,jpg,png,webp,gif,pdf,txt,doc,docx'],
            'attachment_url' => ['nullable', 'string', 'max:1000'],
        ]);

        // Normalize and fallback priority & type
        $rawPriority = strtolower(trim((string) $request->input('priority', 'medium')));
        $validPriorities = ['low', 'medium', 'high'];
        $priority = in_array($rawPriority, $validPriorities, true) ? $rawPriority : 'medium';

        $rawType = strtolower(trim((string) $request->input('type', 'general')));
        $typeMap = [
            'billing' => 'billing',
            'technical' => 'technical',
            'general' => 'general',
            'feedback' => 'feedback',
            'billing_invoice' => 'billing',
            'technical_issue' => 'technical',
            'general_inquiry' => 'general',
            'feature_request' => 'feedback',
        ];
        $type = $typeMap[$rawType] ?? 'general';

        // Process file attachment if uploaded
        $attachmentUrl = $request->input('attachment_url');
        if ($request->hasFile('attachment') && $request->file('attachment')->isValid()) {
            $file = $request->file('attachment');
            $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
            $path = $file->storeAs("support-tickets/{$tenantId}", $filename, 'public');
            $attachmentUrl = '/storage/' . $path;
        }

        // Commit database records first inside transaction
        $ticket = DB::transaction(function () use ($request, $user, $tenantId, $priority, $type, $attachmentUrl) {
            $createdTicket = SupportTicket::create([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'subject' => trim($request->subject),
                'description' => trim($request->description),
                'type' => $type,
                'priority' => $priority,
                'status' => 'open',
            ]);

            // Add the initial description as the first message thread item
            SupportTicketMessage::create([
                'support_ticket_id' => $createdTicket->id,
                'user_id' => $user->id,
                'message' => trim($request->description),
                'attachment_url' => $attachmentUrl,
                'is_admin_reply' => false,
            ]);

            return $createdTicket;
        });

        // Dispatch admin notification & broadcast safely OUTSIDE the transaction
        try {
            $tenantName = $user->tenant ? $user->tenant->company_name : "Tenant #{$tenantId}";
            $userName = "{$user->first_name} {$user->last_name}";
            $adminNotif = AdminNotification::create([
                'type' => 'support_ticket_created',
                'title' => "New Support Ticket #{$ticket->id}",
                'body' => "{$userName} ({$tenantName}) created ticket: \"{$ticket->subject}\"",
                'data' => [
                    'ticket_id' => $ticket->id,
                    'tenant_id' => $tenantId,
                    'user_name' => $userName,
                    'company_name' => $tenantName,
                    'priority' => $ticket->priority,
                    'action_url' => "/superadmin/tickets?ticketId={$ticket->id}",
                ],
            ]);

            event(new AdminNotificationBroadcastEvent($adminNotif));
        } catch (\Throwable $e) {
            Log::warning('Non-fatal: Failed to dispatch admin notification/broadcast for ticket creation: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Support ticket created successfully.',
            'ticket' => $ticket->load(['user:id,first_name,last_name,email', 'messages.user:id,first_name,last_name']),
        ], 201);
    }

    /**
     * Display the specified support ticket with messages.
     */
    public function show(Request $request, $id)
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'No active workspace found.'], 400);
        }

        $ticket = SupportTicket::where('tenant_id', $tenantId)
            ->with([
                'user:id,first_name,last_name,email',
                'messages.user:id,first_name,last_name',
                'messages.admin:id,first_name,last_name',
            ])
            ->findOrFail($id);

        return response()->json([
            'ticket' => $ticket,
        ]);
    }

    /**
     * Add a message reply to the specified support ticket thread.
     */
    public function reply(Request $request, $id)
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'No active workspace found.'], 400);
        }

        $ticket = SupportTicket::where('tenant_id', $tenantId)->findOrFail($id);

        $request->validate([
            'message' => ['nullable', 'string'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:jpeg,jpg,png,webp,gif,pdf,txt,doc,docx'],
            'attachment_url' => ['nullable', 'string', 'max:1000'],
        ]);

        if (!$request->filled('message') && !$request->hasFile('attachment') && !$request->filled('attachment_url')) {
            return response()->json([
                'message' => 'Please provide a message or an attachment.',
                'errors' => ['message' => ['The message or attachment field is required.']]
            ], 422);
        }

        // Process file attachment if uploaded
        $attachmentUrl = $request->input('attachment_url');
        if ($request->hasFile('attachment') && $request->file('attachment')->isValid()) {
            $file = $request->file('attachment');
            $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
            $path = $file->storeAs("support-tickets/{$tenantId}", $filename, 'public');
            $attachmentUrl = '/storage/' . $path;
        }

        $messageContent = trim((string) $request->input('message', ''));
        if (empty($messageContent) && !empty($attachmentUrl)) {
            $messageContent = '[Attachment]';
        }

        $message = DB::transaction(function () use ($messageContent, $attachmentUrl, $ticket, $user) {
            // Update ticket status to open when user sends a new reply to keep admin updated
            if ($ticket->status === 'resolved' || $ticket->status === 'closed') {
                $ticket->update(['status' => 'open']);
            } else {
                $ticket->touch(); // touch updated_at timestamp
            }

            return SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => $user->id,
                'message' => $messageContent,
                'attachment_url' => $attachmentUrl,
                'is_admin_reply' => false,
            ]);
        });

        // Dispatch admin notification & broadcast safely OUTSIDE the transaction
        try {
            $userName = "{$user->first_name} {$user->last_name}";
            $adminNotif = AdminNotification::create([
                'type' => 'support_ticket_reply',
                'title' => "New Reply on Ticket #{$ticket->id}",
                'body' => "{$userName} replied to \"{$ticket->subject}\"",
                'data' => [
                    'ticket_id' => $ticket->id,
                    'tenant_id' => $tenantId,
                    'user_name' => $userName,
                    'action_url' => "/superadmin/tickets?ticketId={$ticket->id}",
                ],
            ]);

            event(new AdminNotificationBroadcastEvent($adminNotif));
        } catch (\Throwable $e) {
            Log::warning('Non-fatal: Failed to dispatch admin notification for ticket reply: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Reply posted successfully.',
            'reply' => $message->load(['user:id,first_name,last_name']),
        ]);
    }

    /**
     * Update status (e.g. close or resolve) of the specified support ticket by tenant.
     */
    public function updateStatus(Request $request, $id)
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'No active workspace found.'], 400);
        }

        $ticket = SupportTicket::where('tenant_id', $tenantId)->findOrFail($id);

        $request->validate([
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        $ticket->update([
            'status' => $request->status,
        ]);

        return response()->json([
            'message' => 'Ticket status updated successfully.',
            'ticket' => $ticket,
        ]);
    }

    /**
     * Close the specified support ticket by tenant.
     */
    public function close(Request $request, $id)
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(['message' => 'No active workspace found.'], 400);
        }

        $ticket = SupportTicket::where('tenant_id', $tenantId)->findOrFail($id);

        $ticket->update([
            'status' => 'closed',
        ]);

        return response()->json([
            'message' => 'Ticket closed successfully.',
            'ticket' => $ticket,
        ]);
    }
}
