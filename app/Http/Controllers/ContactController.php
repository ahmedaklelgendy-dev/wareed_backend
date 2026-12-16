<?php

namespace App\Http\Controllers;

use App\Services\UploadService;
use App\Support\ApiException;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContactController
{
    public function __construct(private readonly UploadService $upload) {}

    public static function format(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'userId' => $row->user_id !== null ? (int) $row->user_id : null,
            'name' => $row->name,
            'email' => $row->email,
            'phone' => $row->phone,
            'message' => $row->message,
            'imageUrl' => $row->image_url,
            'status' => $row->status,
            'isRead' => (bool) $row->is_read,
            'adminReply' => $row->admin_reply,
            'repliedAt' => Validation::iso($row->replied_at),
            'createdAt' => Validation::iso($row->created_at),
        ];
    }

    public function store(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        $message = is_string($request->input('message')) ? trim($request->input('message')) : '';
        $email = is_string($request->input('email')) && trim($request->input('email')) !== '' ? trim($request->input('email')) : null;
        $phone = is_string($request->input('phone')) && trim($request->input('phone')) !== '' ? trim($request->input('phone')) : null;
        $imageDataUrl = $request->input('imageDataUrl');

        if ($name === '' || mb_strlen($name) > 120) {
            throw ApiException::validation('invalid name');
        }
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ApiException::validation('invalid email');
        }
        if ($message === '' || mb_strlen($message) > 2000) {
            throw ApiException::validation('invalid contact message');
        }

        $imageUrl = null;
        if (is_string($imageDataUrl) && trim($imageDataUrl) !== '') {
            $imageUrl = $this->upload->save($imageDataUrl)['url'];
        }

        $id = DB::table('contact_messages')->insertGetId([
            'user_id' => $user->id,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'message' => $message,
            'image_url' => $imageUrl,
            'status' => 'open',
            'is_read' => false,
            'created_at' => now(),
        ]);

        $row = DB::table('contact_messages')->where('id', $id)->first();
        return response()->json(self::format($row), 201);
    }

    public function mine(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $rows = DB::table('contact_messages')->where('user_id', $user->id)->orderByDesc('created_at')->get();
        return response()->json(['items' => $rows->map(fn ($r) => self::format($r))->all()]);
    }
}
