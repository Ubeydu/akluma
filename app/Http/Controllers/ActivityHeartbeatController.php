<?php

namespace App\Http\Controllers;

use App\Http\Requests\ActivityHeartbeatRequest;
use App\Models\UserActivityDay;
use Illuminate\Http\Response;

class ActivityHeartbeatController extends Controller
{
    public function __invoke(ActivityHeartbeatRequest $request): Response
    {
        $user = $request->user();
        $date = $user->currentActivityDate();
        $source = $request->validated('source');

        UserActivityDay::query()->upsert(
            [['user_id' => $user->id, 'date' => $date]],
            ['user_id', 'date'],
            ['user_id'],
        );

        UserActivityDay::query()
            ->where('user_id', $user->id)
            ->where('date', $date)
            ->increment("seconds_via_{$source}", $request->validated('seconds'), ["via_{$source}" => true]);

        return response()->noContent();
    }
}
