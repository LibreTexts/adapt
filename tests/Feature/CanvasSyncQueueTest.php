<?php

namespace Tests\Feature;

use App\Jobs\ProcessCanvasAssignmentSync;
use Aws\Sqs\SqsClient;
use Illuminate\Queue\SqsQueue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * On Vapor, queued jobs go to SQS, where a queue name that isn't a real queue makes every dispatch fail with
 * "The specified queue does not exist". The Canvas sync only names a queue when one is set up.
 */
class CanvasSyncQueueTest extends TestCase
{
    private function sqs(): SqsQueue
    {
        $client = new SqsClient(['region' => 'us-west-1', 'version' => 'latest',
            'credentials' => ['key' => 'x', 'secret' => 'x']]);
        return new SqsQueue($client, 'adapt-production', 'https://sqs.us-west-1.amazonaws.com/123456789012');
    }

    #[Test]
    public function without_a_canvas_sync_queue_the_job_goes_on_the_connections_own_queue()
    {
        config(['queue.canvas_sync_queue' => null]);
        $job = new ProcessCanvasAssignmentSync(1);
        $this->assertNull($job->queue);
        $this->assertEquals('https://sqs.us-west-1.amazonaws.com/123456789012/adapt-production', $this->sqs()->getQueue($job->queue));
    }

    #[Test]
    public function a_blank_canvas_sync_queue_counts_as_unset()
    {
        config(['queue.canvas_sync_queue' => '  ']);
        $this->assertNull((new ProcessCanvasAssignmentSync(1))->queue);
    }

    #[Test]
    public function a_canvas_sync_queue_that_is_set_up_is_used()
    {
        config(['queue.canvas_sync_queue' => 'adapt-production-canvas-sync']);
        $job = new ProcessCanvasAssignmentSync(1, [5]);
        $this->assertEquals('adapt-production-canvas-sync', $job->queue);
        $this->assertEquals('https://sqs.us-west-1.amazonaws.com/123456789012/adapt-production-canvas-sync', $this->sqs()->getQueue($job->queue));
    }

    #[Test]
    public function out_of_the_box_the_job_names_no_queue()
    {
        //this was "default", which SQS looked for as .../default and couldn't find
        if (env('CANVAS_SYNC_QUEUE') !== null) {
            $this->markTestSkipped('CANVAS_SYNC_QUEUE is set here.');
        }
        $this->assertNull(config('queue.canvas_sync_queue'));
        $this->assertNull((new ProcessCanvasAssignmentSync(1))->queue);
    }
}
