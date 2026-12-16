<?php

namespace App\Http\Controllers;

use App\Services\AppConfigService;
use App\Support\Messages;
use Illuminate\Http\Request;

class MetaController
{
    public function __construct(private readonly AppConfigService $appConfig) {}

    public function health()
    {
        return response()->json(['ok' => true]);
    }

    public function home()
    {
        return response()->json((object) []);
    }

    public function labels(Request $request)
    {
        $lang = Messages::langOf($request);
        return response()->json([
            'lang' => $lang,
            'labels' => Messages::labelsFor($lang),
        ]);
    }

    public function messages(Request $request)
    {
        $lang = Messages::langOf($request);
        $list = [];
        foreach (array_keys(Messages::CATALOG) as $key) {
            $body = Messages::errorBody($key, 400, $lang);
            $list[] = ['error' => $key, 'code' => $body['code'], 'message' => $body['message']];
        }
        return response()->json(['lang' => $lang, 'messages' => $list]);
    }

    public function forceUpdate(Request $request)
    {
        $version = is_string($request->query('version')) ? $request->query('version') : null;
        $platform = is_string($request->query('platform')) ? $request->query('platform') : null;
        return response()->json($this->appConfig->get($version, $platform, Messages::langOf($request)));
    }
}
