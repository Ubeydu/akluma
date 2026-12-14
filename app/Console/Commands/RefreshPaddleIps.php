<?php

namespace App\Console\Commands;

use App\Http\Middleware\PaddleIpAllowlist;
use App\Services\PaddleClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Caches Paddle's webhook IP ranges for PaddleIpAllowlist (#985). Runs daily and keeps the
 * list for two days, so one failed run changes nothing. A failure or an empty answer
 * leaves the cached list as it was, because an empty allowlist would refuse every webhook.
 */
class RefreshPaddleIps extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:refresh-paddle-ips';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = "Cache Paddle's webhook IP addresses for the allowlist";

    /**
     * Execute the console command.
     */
    public function handle(PaddleClient $paddle): int
    {
        try {
            $cidrs = $paddle->ipAddresses();
        } catch (HttpClientException $exception) {
            Log::warning('Paddle IP list not refreshed: Paddle could not be reached.', ['error' => class_basename($exception)]);
            $this->error('Paddle could not be reached; the cached list is unchanged.');

            return self::FAILURE;
        }

        if ($cidrs === []) {
            Log::warning('Paddle IP list not refreshed: Paddle returned no addresses.');
            $this->error('Paddle returned no addresses; the cached list is unchanged.');

            return self::FAILURE;
        }

        Cache::put(PaddleIpAllowlist::CACHE_KEY, $cidrs, now()->addDays(2));
        $this->info('Cached '.count($cidrs).' Paddle address ranges.');

        return self::SUCCESS;
    }
}
