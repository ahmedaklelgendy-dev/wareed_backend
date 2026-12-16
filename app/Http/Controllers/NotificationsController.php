<?php

namespace App\Http\Controllers;

use App\Services\NotificationsService;
use App\Support\ApiException;
use App\Support\Messages;
use Illuminate\Http\Request;

class NotificationsController
{
    public function __construct(private readonly NotificationsService $notifications) {}

    public function index(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        return response()->json($this->notifications->list((int) $user->id, $request, Messages::langOf($request)));
    }

    public function markRead(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $all = $request->input('all') === true;
        $ids = $request->input('ids');

        if (!$all && (!is_array($ids) || empty($ids))) {
            throw ApiException::validation('send { all: true } or { ids: [...] }');
        }

        return response()->json($this->notifications->markRead((int) $user->id, is_array($ids) ? $ids : null, $all));
    }
}
