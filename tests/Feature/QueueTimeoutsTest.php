<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use ReflectionClass;
use Tests\TestCase;

/**
 * A queue hands a job to another worker once retry_after passes, and with
 * one try that worker marks it failed while the first still runs. Every job
 * must finish, or time out, before then.
 */
class QueueTimeoutsTest extends TestCase
{
    public function test_every_job_times_out_before_the_queue_retries_it(): void
    {
        $jobs = collect(File::files(app_path('Jobs')))->map(fn ($file) => 'App\\Jobs\\'.$file->getFilenameWithoutExtension());
        $this->assertContains('App\\Jobs\\UpdateOnGitHub', $jobs);

        foreach (['database', 'redis', 'beanstalkd'] as $connection) {
            $retryAfter = config("queue.connections.{$connection}.retry_after");
            foreach ($jobs as $job) {
                // Without its own timeout, a job gets the worker's default of 60 seconds
                $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? 60;
                $this->assertLessThan($retryAfter, $timeout, "{$job} on {$connection}");
            }
        }
    }
}
