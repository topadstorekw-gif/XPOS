<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RepairTicket;
use App\Models\RepairTicketPart;
use App\Services\License\LicenseService;
use App\Services\RepairService;
use App\Support\CompanySettings;
use Illuminate\Http\Request;

/**
 * /r/{token} — the repair quote page sent to the customer by WhatsApp (no login):
 * device, inspection summary, parts + labor, total, deposit, status; approve / reject while "awaiting approval".
 * No cost data. Hard lock only (423) when the license is not valid; nothing is deleted.
 */
class PublicRepairController extends Controller
{
    public function page(Request $request, string $token, LicenseService $license, RepairService $service)
    {
        if ($locked = $this->locked($license)) {
            return $locked;
        }
        $ticket = RepairTicket::query()->where('public_token', $token)->with('branch:id,name,phone', 'parts.product:id,name,name_en')->firstOrFail();

        return $this->render($ticket, $service, $request->query('done'));
    }

    /** POST /r/{token} decision=approve|reject */
    public function decide(Request $request, string $token, LicenseService $license, RepairService $service)
    {
        if ($locked = $this->locked($license)) {
            return $locked;
        }
        $data = $request->validate(['decision' => 'required|in:approve,reject']);
        $ticket = RepairTicket::query()->where('public_token', $token)->firstOrFail();
        $service->customerDecision($ticket, $data['decision'] === 'approve');
        $lang = app()->getLocale() === 'en' ? '&lang=en' : '';

        return redirect('/r/'.$token.'?done='.$data['decision'].$lang, 303);
    }

    protected function locked(LicenseService $license)
    {
        if ($license->state()['valid']) {
            return null;
        }
        $l = app()->getLocale();

        return response('<!DOCTYPE html><html lang="'.$l.'" dir="'.($l === 'en' ? 'ltr' : 'rtl').'"><meta charset="utf-8"><body style="font-family:system-ui;padding:24px">'
            .'<h1>'.e(__('تم إيقاف النظام')).'</h1><p>'.e(__('يرجى التواصل مع المتجر.')).' (LICENSE_LOCKED)</p></body></html>', 423, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    protected function render(RepairTicket $ticket, RepairService $service, ?string $done)
    {
        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);

        return response(view('repairs.public', [
            'ticket' => $ticket,
            'totals' => $service->totals($ticket),
            'parts' => $ticket->parts->whereIn('status', [RepairTicketPart::RESERVED, RepairTicketPart::CONSUMED])->values(),
            'company' => CompanySettings::get('company.name', config('app.name')),
            'money' => fn ($n) => number_format((float) $n, $decimals).' '.$currency,
            'done' => in_array($done, ['approve', 'reject'], true) ? $done : null,
            'canDecide' => $ticket->status === RepairTicket::AWAITING && ! $ticket->customer_decision,
            'warranty' => RepairService::warrantyState($ticket),
        ])->render(), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex']);
    }
}
