<?php

namespace Modules\Admin\Http\Controllers\Company;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\SupportChannel;
use Modules\Admin\Models\SupportTicket;
use Modules\Admin\Models\TicketMessage;
use Modules\Admin\Services\SupportTicketNumberAllocator;

/**
 * Technical support (COMPANY_DASHBOARD_API_SPEC.md §5.1.8).
 */
class SupportController extends AsabController
{
    public function channels(): JsonResponse
    {
        return $this->run(fn () => $this->listResponse(
            SupportChannel::orderBy('sort_order')->get()->map(fn (SupportChannel $c) => [
                'key' => $c->key, 'labelAr' => $c->label_ar, 'labelEn' => $c->label_en, 'value' => $c->value,
                'hoursAr' => $c->hours_ar, 'hoursEn' => $c->hours_en, 'isAvailable' => (bool) $c->is_available, 'icon' => $c->icon,
            ])->all()
        ));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $data = $request->validate([
                'category' => 'required|in:subscription,technical,general_inquiry,feature_request,billing,other',
                'subject' => 'sometimes|string|max:200', 'body' => 'required|string|min:10',
                'priority' => 'sometimes|in:low,normal,high,urgent', 'attachments' => 'sometimes|array',
            ]);
            $ticket = app(SupportTicketNumberAllocator::class)->create([
                'company_id' => $request->user()->company_id, 'opened_by_id' => $request->user()->id,
                'category' => $data['category'], 'subject' => $data['subject'] ?? $this->subjectFor($data['category']),
                'body' => $data['body'], 'priority' => $data['priority'] ?? 'normal', 'status' => 'open',
            ]);

            return $this->created($this->present($ticket));
        });
    }

    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $user = $request->user();
            $q = SupportTicket::where('company_id', $user->company_id);
            if (! $user->hasAsabRole('company-admin')) {
                $q->where('opened_by_id', $user->id);
            }
            if ($status = $request->query('status')) {
                $q->whereIn('status', explode(',', $status));
            }
            if ($cat = $request->query('category')) {
                $q->where('category', $cat);
            }
            $pageSize = max(1, min((int) $request->query('pageSize', 20), 100));
            $page = $q->orderByDesc('created_at')->paginate($pageSize);

            return $this->paginated(
                $page,
                collect($page->items())->map(fn (SupportTicket $t) => $this->present($t))->all()
            );
        });
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $ticket = $this->findOwned($request, $id);
            $attachments = \Modules\Admin\Models\TicketAttachment::where('ticket_id', $ticket->id)
                ->orderBy('uploaded_at')
                ->get()
                ->map(fn (\Modules\Admin\Models\TicketAttachment $att) => [
                    'id' => $att->id,
                    'filename' => $att->filename,
                    'mimeType' => $att->mime_type,
                    'size' => $att->size,
                    'uploadedAt' => optional($att->uploaded_at)->toIso8601String(),
                    'downloadUrl' => "/api/v1/company/me/support/tickets/{$ticket->id}/attachments/{$att->id}/download",
                ])->all();

            return $this->ok(array_merge($this->present($ticket), [
                'messages' => $ticket->messages->map(fn (TicketMessage $m) => [
                    'id' => $m->id, 'authorId' => $m->author_id, 'authorType' => $m->author_type,
                    'body' => $m->body, 'createdAt' => optional($m->created_at)->toIso8601String(),
                ])->all(),
                'attachments' => $attachments,
            ]));
        });
    }

    public function reply(Request $request, \Modules\Admin\Services\RealtimeBroadcaster $rt, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $rt, $id) {
            $ticket = $this->findOwned($request, $id);
            $data = $request->validate(['body' => 'required|string|min:1', 'attachments' => 'sometimes|array']);
            $msg = TicketMessage::create([
                'ticket_id' => $ticket->id, 'author_id' => $request->user()->id, 'author_type' => 'customer',
                'body' => $data['body'], 'created_at' => now(),
            ]);
            $ticket->update(['status' => $ticket->status === 'waiting_customer' ? 'open' : $ticket->status]);

            // Notify the ticket opener of a new reply (spec §8) — unless they wrote it themselves.
            if ($ticket->opened_by_id && $ticket->opened_by_id !== $request->user()->id) {
                $rt->supportTicketReplied($msg, $ticket->opened_by_id);
            }

            return $this->created(['id' => $msg->id, 'ticketId' => $ticket->id, 'body' => $msg->body]);
        });
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $ticket = $this->findOwned($request, $id);
            $ticket->update(['status' => 'closed', 'closed_at' => now()]);

            return $this->ok($this->present($ticket->fresh()));
        });
    }

    public function addAttachment(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $ticket = $this->findOwned($request, $id);
            $request->validate([
                'file' => 'required|file|max:5120|mimes:pdf,png,jpg,jpeg,webp,txt,csv,xlsx,xls,doc,docx',
            ]);
            $file = $request->file('file');
            $filename = basename((string) $file->getClientOriginalName());
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $mime = strtolower((string) ($file->getClientMimeType() ?: $file->getMimeType()));
            if (in_array($ext, ['php', 'phtml', 'phar', 'html', 'htm', 'svg', 'js', 'exe', 'sh', 'bat', 'cmd', 'ps1'], true)
                || in_array($mime, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/x-php', 'text/x-php', 'application/javascript', 'text/javascript', 'application/x-msdownload', 'application/x-sh'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file' => ['Unsupported or unsafe file type.'],
                ]);
            }

            $key = $file->store('ticket-attachments', 'local');
            $att = \Modules\Admin\Models\TicketAttachment::create([
                'ticket_id' => $ticket->id, 'filename' => $filename, 'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(), 'storage_key' => $key, 'uploaded_by_id' => $request->user()->id, 'uploaded_at' => now(),
            ]);

            return $this->created([
                'id' => $att->id,
                'filename' => $att->filename,
                'mimeType' => $att->mime_type,
                'size' => $att->size,
                'downloadUrl' => "/api/v1/company/me/support/tickets/{$ticket->id}/attachments/{$att->id}/download",
            ]);
        });
    }

    public function downloadAttachment(Request $request, string $id, string $attachmentId)
    {
        try {
            $ticket = $this->findOwned($request, $id);
        } catch (AsabException $e) {
            return $this->fail($e->errorCode, $e->getMessage(), $e->messageAr, $e->details, $e->status);
        }

        $att = \Modules\Admin\Models\TicketAttachment::where('ticket_id', $ticket->id)->findOrFail($attachmentId);

        $disk = Storage::disk('local')->exists($att->storage_key)
            ? 'local'
            : (Storage::disk('public')->exists($att->storage_key) ? 'public' : null);

        if ($disk === null) {
            abort(404, 'Attachment not found');
        }

        return Storage::disk($disk)->response(
            $att->storage_key,
            basename((string) $att->filename),
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function findOwned(Request $request, string $id): SupportTicket
    {
        $user = $request->user();
        $ticket = SupportTicket::where('company_id', $user->company_id)->findOrFail($id);
        if (! $user->hasAsabRole('company-admin') && $ticket->opened_by_id !== $user->id) {
            throw new AsabException('WRONG_ROLE', 'Not your ticket', 'ليست تذكرتك', 403);
        }

        return $ticket;
    }

    private function present(SupportTicket $t): array
    {
        return [
            'id' => $t->id, 'publicId' => $t->public_id, 'category' => $t->category, 'subject' => $t->subject,
            'body' => $t->body, 'priority' => $t->priority, 'status' => $t->status,
            'createdAt' => optional($t->created_at)->toIso8601String(), 'resolvedAt' => optional($t->resolved_at)->toIso8601String(),
        ];
    }

    private function subjectFor(string $category): string
    {
        return [
            'subscription' => 'استفسار عن الاشتراك', 'technical' => 'مشكلة تقنية', 'general_inquiry' => 'استفسار عام',
            'feature_request' => 'طلب ميزة', 'billing' => 'استفسار عن الفوترة', 'other' => 'أخرى',
        ][$category] ?? 'تذكرة دعم';
    }
}
