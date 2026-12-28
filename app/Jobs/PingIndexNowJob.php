<?php

namespace App\Jobs;

use App\Services\IndexNowService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one IndexNow ping for changed public URLs.
 *
 * Dispatched with afterResponse() from IndexNowService::queue(), so it runs
 * after the admin response is sent (or on a queue worker when one is
 * configured). A failed ping is logged inside the service and never fails
 * the job or the admin save that triggered it.
 */
class PingIndexNowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * @param  array<int, string>  $urls
     */
    public function __construct(public array $urls) {}

    public function handle(): void
    {
        IndexNowService::submit($this->urls);
    }
}
