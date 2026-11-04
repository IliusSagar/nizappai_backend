<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Mail\SupportTicketReplyMail;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AdminSupportTicketController extends Controller
{
    /**
     * Display a listing of all support tickets across all tenants.
     */
    public function index(Request $request): JsonResponse
    {
        $query = SupportTicket::with(['user:id,first_name,last_name,email', 'tenant:id,company_name,domain'])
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

        if ($request->filled('tenant_id') && $request->tenant_id !== 'all') {
            $query->where('tenant_id', $request->tenant_id);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('id', $search)
                  ->orWhereHas('tenant', function ($tq) use ($search) {
                      $tq->where('company_name', 'like', "%{$search}%")
                         ->orWhere('domain', 'like', "%{$search}%");
                  })
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('first_name', 'like', "%{$search}%")
                         ->orWhere('last_name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        $tickets = $query->paginate(15);

        return response()->json([
            'tickets' => $tickets,
        ]);
    }

    /**
     * Display the specified support ticket with messages.
     */
    public function show(Request $request, $id): JsonResponse
    {
        $ticket = SupportTicket::with([
            'user:id,first_name,last_name,email',
            'tenant:id,company_name,domain',
            'messages.user:id,first_name,last_name,email',
            'messages.admin:id,first_name,last_name,email',
        ])->findOrFail($id);

        return response()->json([
            'ticket' => $ticket,
        ]);
    }

    /**
     * Add a message reply to the specified support ticket thread.
     */
    public function reply(Request $request, $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);
        $admin = $request->user();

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
            $path = $file->storeAs("support-tickets/admin", $filename, 'public');
            $attachmentUrl = '/storage/' . $path;
        }

        $messageContent = trim((string) $request->input('message', ''));
        if (empty($messageContent) && !empty($attachmentUrl)) {
            $messageContent = '[Attachment]';
        }

        $message = DB::transaction(function () use ($messageContent, $attachmentUrl, $ticket, $admin) {
            // Keep ticket status open or update if needed, but reply defaults status to open if resolved or closed
            if ($ticket->status === 'resolved' || $ticket->status === 'closed') {
                $ticket->update(['status' => 'open']);
            } else {
                $ticket->touch(); // Update the updated_at timestamp
            }

            return SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'user_id' => null,
                'admin_id' => $admin?->id,
                'message' => $messageContent,
                'attachment_url' => $attachmentUrl,
                'is_admin_reply' => true,
            ]);
        });

        // Create user/tenant notification & send email safely OUTSIDE the transaction
        try {
            NotificationService::createAndBroadcast(
                $ticket->tenant_id,
                $ticket->user_id,
                "Support Ticket Reply: #{$ticket->id}",
                "Administrator replied: " . Str::limit($messageContent, 80),
                "support_ticket_reply",
                [
                    'ticket_id' => $ticket->id,
                    'action_url' => "/help/tickets?ticketId={$ticket->id}",
                ]
            );

            // Send ticket reply email to user if user exists
            $ticketUser = User::find($ticket->user_id);
            if ($ticketUser && !empty($ticketUser->email)) {
                $frontendUrl = AppServiceProvider::getFrontendUrl($ticketUser);
                $actionUrl = "{$frontendUrl}/help/tickets?ticketId={$ticket->id}";

                Mail::to($ticketUser->email)->send(
                    new SupportTicketReplyMail($ticket->id, $messageContent, $actionUrl)
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Non-fatal: Failed to dispatch user notification or email for admin ticket reply: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Reply sent successfully.',
            'reply' => $message->load(['admin:id,first_name,last_name']),
        ], 201);
    }

    /**
     * Update the status of the specified support ticket.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $ticket = SupportTicket::findOrFail($id);

        $request->validate([
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        $previousStatus = $ticket->status;
        $ticket->update([
            'status' => $request->status,
        ]);

        // Dispatch notification to tenant user on status update
        if ($previousStatus !== $request->status) {
            try {
                $statusFormatted = ucfirst(str_replace('_', ' ', $request->status));
                NotificationService::createAndBroadcast(
                    $ticket->tenant_id,
                    $ticket->user_id,
                    "Ticket #{$ticket->id} Status Updated",
                    "Your ticket \"{$ticket->subject}\" status changed to {$statusFormatted}.",
                    "support_ticket_status",
                    [
                        'ticket_id' => $ticket->id,
                        'status' => $request->status,
                        'action_url' => "/help/tickets?ticketId={$ticket->id}",
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('Non-fatal: Failed to dispatch user notification for ticket status update: ' . $e->getMessage());
            }
        }

        return response()->json([
            'message' => 'Ticket status updated successfully.',
            'ticket' => $ticket,
        ]);
    }
}
