<?php

namespace App\Jobs;

use App\Models\AuditCompetitorComparison;
use App\Services\PublicCompetitorResearch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CompareAuditCompetitor implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public bool $failOnTimeout = true;

    public function __construct(public int $comparisonId, public int $attempt) {}

    public function handle(PublicCompetitorResearch $research): void
    {
        $current = AuditCompetitorComparison::whereKey($this->comparisonId)->where('attempts', $this->attempt);
        if (! (clone $current)->where('status', 'queued')->update(['status' => 'running'])) {
            return;
        }

        $comparison = $current->with('audit')->firstOrFail();
        if ($comparison->audit->hasExpired()) {
            $comparison->update(['status' => 'failed']);

            return;
        }

        $result = $research->compare($comparison->audit, $comparison->domain, $comparison->result);
        $status = match (count($result['unavailable'])) {
            0 => 'completed',
            2 => 'failed',
            default => 'partial',
        };
        $comparison->update(['result' => $result, 'status' => $status]);
    }

    public function failed(?Throwable $exception): void
    {
        AuditCompetitorComparison::whereKey($this->comparisonId)->where('attempts', $this->attempt)
            ->whereIn('status', ['queued', 'running'])->update(['status' => 'failed']);
    }
}
