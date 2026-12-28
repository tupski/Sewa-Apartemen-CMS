<?php

namespace App\Console\Commands;

use App\Services\PostUpdateActionService;
use Illuminate\Console\Command;

/**
 * Detached runner for dashboard post-update actions.
 *
 * Spawned in the background (nohup) by PostUpdateActionService::start() so
 * long commands (npm ci/build, composer install) are not killed by the
 * nginx/PHP-FPM request timeout. Writes progress to the job log/status files
 * under storage/app/post-update/; the dashboard polls the status endpoint.
 * Not meant to be run by hand — {token} must match the persisted job.
 */
class RunPostUpdateAction extends Command
{
    protected $signature = 'post-update:run {action} {token}';

    protected $description = 'Run one allowlisted post-update action as a detached background job (dashboard internal)';

    protected $hidden = true;

    public function handle(PostUpdateActionService $actions): int
    {
        return $actions->executeDetached(
            (string) $this->argument('action'),
            (string) $this->argument('token'),
        );
    }
}
