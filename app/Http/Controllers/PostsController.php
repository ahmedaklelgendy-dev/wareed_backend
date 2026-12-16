<?php

namespace App\Http\Controllers;

use App\Support\ApiException;
use App\Support\Pagination;
use App\Support\Serializers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostsController
{
    public function index(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $limit = min(max((int) $request->query('limit', 20) ?: 20, 1), 50);
        $page = Pagination::parsePageNumber($request->query('page'));
        $before = $request->query('before');
        $hasPage = $request->query->has('page');

        $hiddenIds = DB::table('reports')->where('reporter_id', $user->id)->pluck('post_id')->all();

        $base = DB::table('posts')
            ->where('type', 'normal')
            ->where('status', 'open')
            ->when(!empty($hiddenIds), fn ($q) => $q->whereNotIn('id', $hiddenIds));

        $total = (int) (clone $base)->count();

        $query = (clone $base)->orderByDesc('id');
        if ($before !== null && is_numeric($before)) {
            $query->where('id', '<', (int) $before);
        } elseif ($hasPage) {
            $query->offset(($page - 1) * $limit);
        }

        $rows = $query->limit($limit)->get();
        $last = $rows->last();

        return response()->json([
            'items' => $this->decorate($rows->all(), (int) $user->id),
            'nextBefore' => $rows->count() === $limit && $last ? (int) $last->id : null,
            'pagination' => Pagination::pageMeta($total, $page, $limit),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $text = $this->validateText($request->input('text'));

        $id = DB::table('posts')->insertGetId([
            'author_id' => $user->id,
            'type' => 'normal',
            'text' => $text,
            'status' => 'open',
            'created_at' => now(),
        ]);

        return response()->json($this->getOne($id, (int) $user->id), 201);
    }

    public function show(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        return response()->json($this->getOne($this->requirePost($id)->id, (int) $user->id));
    }

    public function update(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $post = $this->requirePost($id);
        if ((int) $post->author_id !== (int) $user->id) {
            throw ApiException::forbidden('not your post');
        }
        $text = $this->validateText($request->input('text'));

        DB::table('posts')->where('id', $post->id)->update([
            'text' => $text,
            'updated_at' => now(),
        ]);

        return response()->json($this->getOne((int) $post->id, (int) $user->id));
    }

    public function destroy(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $post = $this->requirePost($id);
        if ((int) $post->author_id !== (int) $user->id) {
            throw ApiException::forbidden('not your post');
        }

        DB::transaction(function () use ($post) {
            DB::table('reports')->where('post_id', $post->id)->delete();
            DB::table('post_reactions')->where('post_id', $post->id)->delete();
            DB::table('posts')->where('id', $post->id)->delete();
        });

        return response()->json(['ok' => true]);
    }

    public function react(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $post = $this->requirePost($id);
        $reaction = $request->input('reaction');

        if ($reaction !== null && !in_array($reaction, ['like', 'dislike'], true)) {
            throw ApiException::validation('reaction must be like, dislike or null');
        }

        if ($reaction === null) {
            DB::table('post_reactions')->where('post_id', $post->id)->where('user_id', $user->id)->delete();
        } else {
            DB::table('post_reactions')->updateOrInsert(
                ['post_id' => $post->id, 'user_id' => $user->id],
                ['value' => $reaction === 'like' ? 1 : -1, 'updated_at' => now()]
            );
        }

        return response()->json($this->getOne((int) $post->id, (int) $user->id));
    }

    private function validateText(mixed $raw): string
    {
        if (!is_string($raw) || trim($raw) === '' || mb_strlen(trim($raw)) > 1000) {
            throw ApiException::validation('text is required (max 1000 characters)');
        }
        return trim($raw);
    }

    private function requirePost(string $id): object
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw ApiException::notFound('post not found');
        }
        $post = DB::table('posts')->where('id', (int) $id)->where('type', 'normal')->first();
        if (!$post) {
            throw ApiException::notFound('post not found');
        }
        return $post;
    }

    private function getOne(int $id, int $viewerId): array
    {
        $row = DB::table('posts')->where('id', $id)->first();
        return $this->decorate([$row], $viewerId)[0];
    }

    private function decorate(array $rows, int $viewerId): array
    {
        if (empty($rows)) {
            return [];
        }
        $postIds = array_map(fn ($r) => (int) $r->id, $rows);
        $authorIds = array_values(array_unique(array_map(fn ($r) => (int) $r->author_id, $rows)));

        $authors = DB::table('users')->whereIn('id', $authorIds)->pluck('name', 'id');
        $reactions = DB::table('post_reactions')->whereIn('post_id', $postIds)->get();

        $counts = [];
        $mine = [];
        foreach ($reactions as $rx) {
            $pid = (int) $rx->post_id;
            $counts[$pid] ??= ['like' => 0, 'dislike' => 0];
            if ((int) $rx->value === 1) {
                $counts[$pid]['like']++;
            } elseif ((int) $rx->value === -1) {
                $counts[$pid]['dislike']++;
            }
            if ((int) $rx->user_id === $viewerId) {
                $mine[$pid] = (int) $rx->value === 1 ? 'like' : 'dislike';
            }
        }

        return array_map(function ($row) use ($authors, $counts, $mine, $viewerId) {
            $row->author_name = $authors[$row->author_id] ?? '';
            return Serializers::postOut($row, $viewerId, $counts, $mine);
        }, $rows);
    }
}
