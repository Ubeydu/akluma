<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminMetricsService;
use Illuminate\View\View;

class StatsController extends Controller
{
    public function index(AdminMetricsService $metrics): View
    {
        $accounts = $metrics->accountCounts();
        $piggyBanks = $metrics->piggyBankCounts();
        $activeUsers = $metrics->activeUsers();
        $timeSplit = $metrics->timeSplit();

        $stats = [
            'total_users' => $accounts['organic'],
            'admin_users' => $accounts['admins'],
            'suspended_users' => $accounts['suspended'],
            'excluded_users' => $accounts['excluded'],
            'total_piggy_banks' => $piggyBanks['total'],
            'active_piggy_banks' => $piggyBanks['active'],
            'total_scheduled_savings' => $piggyBanks['scheduled_savings'],
            'new_users_this_month' => $accounts['new_this_month'],
        ];

        $engagement = [
            'active_7' => $activeUsers['d7'],
            'active_14' => $activeUsers['d14'],
            'active_30' => $activeUsers['d30'],
            'app_seconds' => $timeSplit['app_seconds'],
            'web_seconds' => $timeSplit['web_seconds'],
        ];

        $registrationsTrend = $metrics->registrationsTrend();

        $overview = [
            'arrive' => $metrics->arrive(),
            'start' => $metrics->start(),
            'keep' => $metrics->keep(),
            'finish' => $metrics->finish(),
            'retention' => $metrics->retentionByMonth(),
        ];

        return view('admin.stats', compact('overview', 'stats', 'engagement', 'registrationsTrend'));
    }
}
