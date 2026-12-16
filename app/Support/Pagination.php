<?php

namespace App\Support;

use Illuminate\Http\Request;

class Pagination
{
    public const DEFAULT_PAGE = 20;
    public const MAX_PAGE = 50;

    public static function wantsPage(Request $request): bool
    {
        return $request->query->has('limit')
            || $request->query->has('cursor')
            || $request->query->has('page');
    }

    public static function parsePageNumber(mixed $value, int $fallback = 1): int
    {
        if ($value === null) {
            return $fallback;
        }
        $str = (string) $value;
        if (!preg_match('/^\d+$/', $str) || (int) $str < 1) {
            throw ApiException::validation('invalid page');
        }
        return (int) $str;
    }

    public static function pageMeta(int $total, int $page, int $limit): array
    {
        return [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $limit)),
        ];
    }

    public static function encodeCursor(int $offset): string
    {
        return rtrim(strtr(base64_encode('o:' . $offset), '+/', '-_'), '=');
    }

    public static function decodeCursor(mixed $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }
        if (!is_string($cursor)) {
            throw ApiException::validation('invalid cursor');
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false || !preg_match('/^o:(\d{1,9})$/', $decoded, $m)) {
            throw ApiException::validation('invalid cursor');
        }
        return (int) $m[1];
    }

    public static function parsePage(Request $request): array
    {
        $rawLimit = $request->query('limit');
        if ($rawLimit !== null && (!is_string($rawLimit) || !preg_match('/^\d{1,4}$/', $rawLimit))) {
            throw ApiException::validation('invalid limit');
        }
        $limit = min(max($rawLimit === null ? self::DEFAULT_PAGE : (int) $rawLimit, 1), self::MAX_PAGE);

        if ($request->query->has('page')) {
            $page = self::parsePageNumber($request->query('page'));
            return ['limit' => $limit, 'offset' => ($page - 1) * $limit, 'page' => $page];
        }

        $offset = self::decodeCursor($request->query('cursor'));
        return ['limit' => $limit, 'offset' => $offset, 'page' => intdiv($offset, $limit) + 1];
    }

    public static function toPaged(array $rows, array $page, ?int $total = null): array
    {
        $hasMore = count($rows) > $page['limit'];
        $items = $hasMore ? array_slice($rows, 0, $page['limit']) : $rows;
        $out = [
            'items' => array_values($items),
            'nextCursor' => $hasMore ? self::encodeCursor($page['offset'] + $page['limit']) : null,
            'hasMore' => $hasMore,
        ];
        if ($total !== null) {
            $out['pagination'] = self::pageMeta($total, $page['page'], $page['limit']);
        }
        return $out;
    }
}
