<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

class AuditCompetitorComparison extends Model
{
    public const DOMAIN_LIMIT = 3;

    protected $fillable = ['website_audit_id', 'domain', 'status', 'attempts', 'result'];

    protected function casts(): array
    {
        return ['result' => 'array', 'attempts' => 'integer'];
    }

    /** Only this projection is passed to the audit report. */
    public function reportRow(bool $includePrivateEdits): object
    {
        $saved = $this->result;
        $result = null;
        if ($saved) {
            $result = Arr::only($saved, ['location', 'language', 'contentStatus', 'llms_comparison']);
            $result['samples'] = [];
            foreach ($saved['samples'] ?? [] as $kind => $group) {
                $result['samples'][$kind] = ['retrieved' => $group['retrieved'], 'terms' => array_map($this->rankingRow(...), $group['terms'])];
            }
            $result['pages'] = array_map(fn (?array $page): ?array => $page === null ? null : Arr::only($page, [
                'final_url', 'title', 'description', 'headings', 'schema', 'canonical_url', 'checked', 'word_count', 'is_indexable', 'internal_links_count',
            ]), $saved['pages'] ?? []);
            $result['gaps_analysed'] = ($saved['edit_version'] ?? null) === 1;
            $result['cases'] = [];
            foreach ($saved['cases'] ?? [] as $case) {
                $row = ['term' => $this->rankingRow($case['term']), ...Arr::only($case, ['own_url', 'signals', 'target_check'])];
                $finding = ($saved['edit_version'] ?? null) === 1 ? ($case['findings'][0] ?? []) : [];
                $row['gap'] = $finding['gap'] ?? null;
                if ($includePrivateEdits && $row['gap'] && filled($case['prompt'] ?? null)) {
                    $row['prompt'] = $case['prompt'];
                    $row['evidence'] = Arr::only($finding, ['competitor_quote', 'own_quote', 'basis_quote']);
                }
                $result['cases'][] = $row;
            }
        }

        return (object) [...$this->only(['id', 'domain', 'status', 'attempts']), 'result' => $result,
            'needs_refresh' => $includePrivateEdits && $saved && ($saved['edit_version'] ?? null) !== 1];
    }

    private function rankingRow(array $row): array
    {
        $result = Arr::only($row, ['term', 'volume', 'intent', 'search_date']);
        foreach (['competitor', 'own'] as $side) {
            $result[$side] = isset($row[$side]) ? Arr::only($row[$side], ['url', 'position', 'referring_domains', 'backlinks', 'links_updated']) : null;
        }

        return $result;
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(WebsiteAudit::class, 'website_audit_id');
    }
}
