<?php

namespace App\Http\Controllers;

use App\Support\ApiException;
use App\Support\Messages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContentController
{
    public const SLUGS = ['privacy', 'terms', 'faq', 'about'];
    public const VERSION = '2026-11-24';

    public const DRAFT_NOTICE = [
        'ar' => 'النص ده بيوصف شغل التطبيق حاليًا. مش سياسة قانونية.',
        'en' => 'This text describes how the app currently works. It is not a legal policy.',
    ];

    public static function defaults(): array
    {
        $path = base_path('database/data/content-defaults.json');
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    public function readDoc(string $slug): array
    {
        if (!in_array($slug, self::SLUGS, true)) {
            throw ApiException::notFound('content not found');
        }
        $saved = DB::table('content_documents')->where('slug', $slug)->first();
        if ($saved) {
            $doc = is_string($saved->document) ? json_decode($saved->document, true) : (array) $saved->document;
            return ['slug' => $slug, 'document' => $doc, 'version' => $saved->version];
        }
        $defaults = self::defaults();
        return ['slug' => $slug, 'document' => $defaults[$slug] ?? ['draft' => true, 'title' => ['ar' => $slug, 'en' => $slug], 'sections' => []], 'version' => self::VERSION];
    }

    public function list(Request $request)
    {
        $lang = Messages::langOf($request);
        $docs = array_map(fn (string $s) => $this->readDoc($s), self::SLUGS);
        $versions = array_map(fn ($d) => $d['version'], $docs);
        sort($versions);

        return response()->json([
            'lang' => $lang,
            'version' => end($versions) ?: self::VERSION,
            'items' => array_map(fn ($d) => [
                'slug' => $d['slug'],
                'title' => $d['document']['title'][$lang] ?? '',
                'isDraft' => (bool) ($d['document']['draft'] ?? false),
            ], $docs),
        ]);
    }

    public function show(Request $request, string $slug)
    {
        $lang = Messages::langOf($request);
        $data = $this->readDoc($slug);
        $doc = $data['document'];
        $draft = (bool) ($doc['draft'] ?? false);

        return response()->json([
            'slug' => $slug,
            'lang' => $lang,
            'version' => $data['version'],
            'title' => $doc['title'][$lang] ?? '',
            'isDraft' => $draft,
            'notice' => $draft ? self::DRAFT_NOTICE[$lang] : null,
            'sections' => array_map(fn ($s) => [
                'id' => $s['id'],
                'heading' => $s['heading'][$lang] ?? '',
                'body' => $s['body'][$lang] ?? '',
            ], $doc['sections'] ?? []),
        ]);
    }
}
