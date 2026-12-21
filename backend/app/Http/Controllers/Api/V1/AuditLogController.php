<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

/** Read-only view of the immutable audit trail. */
class AuditLogController extends Controller
{
    public const ACTIONS = [
        'sale.updated' => 'تعديل فاتورة', 'sale.voided' => 'إلغاء / حذف فاتورة', 'sale.returned' => 'مرتجع مبيعات',
        'purchase.returned' => 'مرتجع مشتريات', 'purchase.cancelled' => 'إلغاء فاتورة شراء',
        'product.activated' => 'تشغيل منتج', 'product.deactivated' => 'إيقاف منتج', 'product.updated' => 'تعديل منتج',
        'product.cost_changed' => 'تغيير سعر الشراء', 'inventory.adjusted' => 'تعديل مخزون يدوي', 'imei.status_changed' => 'تغيير حالة IMEI',
        'stocktake.created' => 'بدء جرد', 'stocktake.submitted' => 'إرسال جرد للاعتماد', 'stocktake.reopened' => 'إعادة فتح جرد',
        'stocktake.approved' => 'اعتماد جرد وتعديل المخزون', 'stocktake.cancelled' => 'إلغاء جرد',
        'transfer.received' => 'استلام نقل', 'transfer.rejected' => 'رفض نقل',
        'cash.closed' => 'إغلاق وردية', 'cash.reviewed' => 'مراجعة وردية',
        'app_order.accepted' => 'قبول طلب تطبيق', 'app_order.rejected' => 'رفض طلب تطبيق',
        'settings.updated' => 'تعديل الإعدادات', 'backup.created' => 'نسخة احتياطية', 'backup.restored' => 'استرجاع نسخة',
        'license.created' => 'إنشاء ترخيص', 'license.updated' => 'تعديل ترخيص', 'license.suspended' => 'إيقاف ترخيص',
        'license.activated' => 'تشغيل ترخيص', 'license.renewed' => 'تجديد ترخيص', 'license.regenerated' => 'إعادة توليد مفتاح',
    ];

    /** GET /audit-logs?action=&user_id=&from=&to=&search= */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('settings');
        $branchId = $this->branchId($request, true);
        $user = $request->user();

        return $this->ok(ActivityLog::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
            ->when($request->input('scope') === 'sensitive', fn ($q) => $q->whereIn('action', array_keys(self::ACTIONS)))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->when($request->filled('search'), fn ($q) => $q->where('properties', 'like', '%'.$request->search.'%'))
            ->with('user:id,name', 'branch:id,code,name')
            ->latest('id')->paginate($this->perPage($request)));
    }

    public function actions()
    {
        app(LicenseGuard::class)->require('settings');

        return $this->ok(self::ACTIONS);
    }
}
