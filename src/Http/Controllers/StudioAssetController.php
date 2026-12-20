<?php

namespace WildFoundry\CodeWeaver\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StudioAssetController
{
    public function css(Request $request): Response
    {
        $path = realpath(__DIR__ . '/../../../resources/dist/studio.css');

        abort_unless($path !== false && is_readable($path), 404);

        $etag = '"' . md5_file($path) . '"';

        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag]);
        }

        return response(file_get_contents($path), 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => $etag,
        ]);
    }
}
