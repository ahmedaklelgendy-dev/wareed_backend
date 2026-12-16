<?php

namespace App\Http\Controllers;

use App\Support\ApiException;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportsController
{
    public function store(Request $request, string $id)
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw ApiException::notFound('post not found');
        }
        $user = $request->attributes->get('auth_user');
        $reason = $request->input('reason');
        if (!is_string($reason) || !in_array($reason, Validation::REPORT_REASONS, true)) {
            throw ApiException::validation('invalid reason');
        }
        $details = $request->input('details');
        if ($details !== null && (!is_string($details) || mb_strlen($details) > 500)) {
            throw ApiException::validation('details must be at most 500 characters');
        }

        $post = DB::table('posts')->where('id', (int) $id)->first(['id', 'author_id']);
        if (!$post) {
            throw ApiException::notFound('post not found');
        }
        if ((int) $post->author_id === (int) $user->id) {
            throw ApiException::validation('cannot report your own post');
        }

        $existing = DB::table('reports')
            ->where('post_id', $post->id)
            ->where('reporter_id', $user->id)
            ->exists();

        if (!$existing) {
            DB::table('reports')->insert([
                'post_id' => $post->id,
                'reporter_id' => $user->id,
                'reason' => $reason,
                'details' => is_string($details) && trim($details) !== '' ? trim($details) : null,
                'status' => 'open',
                'created_at' => now(),
            ]);
        }

        return response()->json(['ok' => true], $existing ? 200 : 201);
    }
}
