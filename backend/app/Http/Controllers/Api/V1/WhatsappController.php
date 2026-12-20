<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsappMessage;
use App\Models\WhatsappMessage;
use Illuminate\Http\Request;

class WhatsappController extends Controller
{
    /** GET /whatsapp/messages?status=failed */
    public function index(Request $request)
    {
        return $this->ok(WhatsappMessage::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('sale_invoice_id'), fn ($q) => $q->where('sale_invoice_id', $request->sale_invoice_id))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** POST /whatsapp/messages/{message}/retry */
    public function retry(WhatsappMessage $message)
    {
        $message->update(['status' => 'queued']);
        SendWhatsappMessage::dispatch($message->id);

        return $this->ok($message, __('تمت إعادة الإرسال'));
    }

    /**
     * POST /whatsapp/webhook/status — delivery-status callback from the gateway.
     * Header: X-Webhook-Token = WHATSAPP_WEBHOOK_TOKEN
     * Body:   { "message_id": 12, "status": "sent|failed|delivered|read", "response": {...} }
     */
    public function statusCallback(Request $request)
    {
        abort_unless(hash_equals((string) config('xpos.whatsapp.webhook.token'), (string) $request->header('X-Webhook-Token')), 401);
        $data = $request->validate(['message_id' => 'required|integer', 'status' => 'required|string|max:20', 'response' => 'nullable|array']);

        $message = WhatsappMessage::findOrFail($data['message_id']);
        $message->update(['status' => $data['status'], 'response' => $data['response'] ?? $message->response]);

        return $this->ok(null);
    }
}
