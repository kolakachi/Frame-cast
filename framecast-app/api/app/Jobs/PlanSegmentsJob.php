<?php

namespace App\Jobs;

use App\Models\Project;
use App\Services\Developer\SegmentPlanner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Makes a segment plan (SegmentPlanner) off the web request; the plan's cache entry says planning, ready or failed. */
class PlanSegmentsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $projectId, public string $planId, public array $input) {}

    public function handle(SegmentPlanner $planner): void
    {
        $project = Project::query()->find($this->projectId);
        if (! $project) return;
        try {
            $planner->plan($project, $this->input, $this->planId);
        } catch (\Throwable $e) {
            report($e);
            $this->markFailed($project, $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException ? $e->getMessage() : 'Planning failed. Try again.');
        }
    }

    public function failed(?\Throwable $e): void
    {
        $project = Project::query()->find($this->projectId);
        if ($project) $this->markFailed($project, 'Planning failed. Try again.');
    }

    private function markFailed(Project $project, string $message): void
    {
        $key = SegmentPlanner::key((int) $project->workspace_id, $this->planId);
        if ((Cache::get($key)['status'] ?? null) === 'ready') return;
        Cache::put($key, ['plan_id' => $this->planId, 'project_id' => $this->projectId, 'status' => 'failed', 'error' => $message], now()->addHours(SegmentPlanner::TTL_HOURS));
    }
}
