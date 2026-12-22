<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\HomeService;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    /** GET /home?branch_id= — today's sales, the user's shift and what needs attention (each block by permission) */
    public function index(Request $request, HomeService $home)
    {
        return $this->ok($home->summary($request->user(), $this->branchId($request, true)));
    }
}
