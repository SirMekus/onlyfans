<?php

namespace App\Http\Controllers;

use App\Support\FakeUpstream;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FakeUpstreamController extends Controller
{
    public function show(Request $request, FakeUpstream $upstream, string $username): Response
    {
        [$status, $headers, $body] = $upstream->respond($request->bearerToken(), strtolower($username));

        return response($body, $status, $headers);
    }
}
