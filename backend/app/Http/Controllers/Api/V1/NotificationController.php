<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /** GET /notifications?branch_id= */
    public function index(Request $request, NotificationService $service)
    {

        return $this->ok($service->feed($request->user(), $this->branchId($request, true)));
    }
}
