<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\License\LicenseGuard;
use App\Services\System\MediaVersionService;
use Illuminate\Http\Request;

/** Home / store page images and their version (cache busting). */
class MediaController extends Controller
{
    public function __construct(protected MediaVersionService $media) {}

    /** GET /media/home — no login: the public store page and the app start screen read it. Never cached. */
    public function home()
    {
        app(LicenseGuard::class)->require('auth');

        return $this->ok($this->media->home())->withHeaders(MediaVersionService::noStoreHeaders());
    }

    /** POST /system/media/publish — owner: new media version now + purge LiteSpeed / CDN. */
    public function publish(Request $request)
    {
        app(LicenseGuard::class)->require('settings');
        if ($request->user()->role?->slug !== Role::OWNER) {
            throw new BusinessException(__('هذه العملية للمالك فقط'), 'forbidden', 403);
        }

        return $this->ok($this->media->publish('manual'), __('تم تحديث صور الواجهة ومسح الكاش'))
            ->withHeaders(MediaVersionService::purgeHeaders() + MediaVersionService::noStoreHeaders());
    }
}
