<?php

namespace App\Http\Controllers;

use App\Services\PaddleWebhookHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives Paddle's notifications at POST /webhooks/paddle (#985), after
 * VerifyPaddleSignature and PaddleIpAllowlist have let the request through.
 *
 * Each event is handled before answering, on purpose (#985, plan step 3): it takes a few
 * indexed queries, well inside Paddle's five seconds, and answering 500 when the work
 * could not be done is what makes Paddle retry. Paddle's own advice is to answer first.
 */
class PaddleWebhookController extends Controller
{
    public function __invoke(Request $request, PaddleWebhookHandler $handler): Response
    {
        $event = json_decode($request->getContent(), true);

        if (! is_array($event) || ! isset($event['event_type'])) {
            Log::warning('Paddle webhook ignored: the body is not an event.');

            return response('', 200);
        }

        return response('', $handler->handle($event) ? 200 : 500);
    }
}
