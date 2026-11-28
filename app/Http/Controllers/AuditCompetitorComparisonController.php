<?php

namespace App\Http\Controllers;

use App\Jobs\CompareAuditCompetitor;
use App\Models\AuditCompetitorComparison;
use App\Models\WebsiteAudit;
use App\Services\CompetitorDomain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AuditCompetitorComparisonController extends Controller
{
    public function __invoke(Request $request, WebsiteAudit $websiteAudit, CompetitorDomain $domains): RedirectResponse
    {
        $owner = $request->routeIs('admin.onboarding.audits.competitors') && $request->user()?->can('view-audit-edit-prompts');
        $unlocked = $request->session()->get('marketing.website_audit_review_ids.'.$websiteAudit->public_id) === true;
        $emailAccess = $request->session()->get('marketing.website_audit_comparison_ids.'.$websiteAudit->public_id) === true;
        abort_unless($websiteAudit->isReadyToDisplay() && ! $websiteAudit->hasExpired()
            && ($owner || ($websiteAudit->report_requested_at && ($unlocked || $emailAccess))), 403);

        $data = $request->validate(['competitor' => ['required', 'string', 'max:2048']]);
        try {
            $domain = $domains->normalize($data['competitor']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['competitor' => $exception->getMessage()]);
        }
        if ($domain === $domains->normalize($websiteAudit->domain)) {
            throw ValidationException::withMessages(['competitor' => 'Enter a different website from the one you audited.']);
        }

        DB::transaction(function () use ($websiteAudit, $domain, $owner): void {
            WebsiteAudit::whereKey($websiteAudit->id)->lockForUpdate()->firstOrFail();
            $comparisons = AuditCompetitorComparison::where('website_audit_id', $websiteAudit->id);
            $comparison = (clone $comparisons)->where('domain', $domain)->first();
            if ($comparison === null && $comparisons->count() >= AuditCompetitorComparison::DOMAIN_LIMIT) {
                throw ValidationException::withMessages(['competitor' => 'This report already has three competitor comparisons.']);
            }
            $upgrade = $owner && $comparison?->status === 'completed' && data_get($comparison->result, 'edit_version') !== 1;
            if ($comparison && ! $upgrade && (! in_array($comparison->status, ['partial', 'failed'], true) || $comparison->attempts >= 3)) {
                return;
            }
            $comparison ??= new AuditCompetitorComparison(['website_audit_id' => $websiteAudit->id, 'domain' => $domain]);
            $comparison->fill(['status' => 'queued', 'attempts' => ($comparison->attempts ?? 0) + 1])->save();
            CompareAuditCompetitor::dispatch($comparison->id, $comparison->attempts)->afterCommit();
        });

        if ($owner) {
            return redirect()->to(route('admin.onboarding.audits.show', $websiteAudit).'#compare-a-competitor');
        }

        $reportUrl = $unlocked ? route('marketing.website-audits.show', $websiteAudit)
            : URL::temporarySignedRoute('marketing.website-audits.full', $websiteAudit->expires_at, ['websiteAudit' => $websiteAudit, 'compare' => 1]);

        return redirect()->to($reportUrl.'#compare-a-competitor');
    }
}
