<section id="compare-a-competitor" aria-labelledby="compare-competitor-title" class="grid min-w-0 gap-6 border-t border-ink/10 pt-8">
    <div class="grid gap-2">
        <h2 id="compare-competitor-title" class="text-2xl font-medium tracking-tight">Compare a competitor</h2>
        <p class="max-w-[65ch] text-base text-ink/65">Find the pages to improve on {{ $audit->domain }} using a competitor’s Google rankings.</p>
    </div>
    @if ($canCompareCompetitor && $competitorComparisons->count() < \App\Models\AuditCompetitorComparison::DOMAIN_LIMIT)
        <form method="POST" action="{{ route($privateEdits ? 'admin.onboarding.audits.competitors' : 'marketing.website-audits.competitors', $audit) }}" class="grid max-w-xl gap-2">
            @csrf
            <label for="competitor-website" class="font-medium">Competitor website address</label>
            <div class="flex flex-col gap-2 sm:flex-row">
                <input id="competitor-website" type="text" name="competitor" inputmode="url" autocapitalize="none" spellcheck="false" required maxlength="2048" value="{{ old('competitor') }}" placeholder="example.co.uk" class="min-w-0 flex-1 rounded-lg border border-ink/25 px-3 py-2">
                <button type="submit" class="min-h-12 rounded-full bg-garden px-5 py-3 font-medium text-white">Compare websites</button>
            </div>
            <p class="text-sm text-ink/65">{{ \App\Models\AuditCompetitorComparison::DOMAIN_LIMIT - $competitorComparisons->count() }} of 3 comparisons available.</p>
        </form>
    @endif
    @error('competitor')<p role="alert" class="text-red-800">{{ $message }}</p>@enderror

    @foreach ($competitorComparisons as $comparison)
        @php
            $result = $comparison->result;
        @endphp
        <article class="grid min-w-0 gap-4 border-t border-ink/10 pt-5">
            <h3 class="break-words text-xl font-medium">{{ $comparison->domain }}</h3>
            @if (in_array($comparison->status, ['queued', 'running'], true))
                <p role="status">Checking rankings and reading the pages.</p>
            @elseif (in_array($comparison->status, ['partial', 'failed'], true))
                <p role="status">Some ranking data was unavailable.</p>
                @if ($canCompareCompetitor && $comparison->attempts < 3)
                    <form method="POST" action="{{ route($privateEdits ? 'admin.onboarding.audits.competitors' : 'marketing.website-audits.competitors', $audit) }}">
                        @csrf
                        <input type="hidden" name="competitor" value="{{ $comparison->domain }}">
                        <button class="font-medium text-garden underline underline-offset-4">Retry comparison</button>
                    </form>
                @endif
            @endif
            @if ($canCompareCompetitor && $comparison->needs_refresh && $comparison->status === 'completed')
                <form method="POST" action="{{ route('admin.onboarding.audits.competitors', $audit) }}">
                    @csrf
                    <input type="hidden" name="competitor" value="{{ $comparison->domain }}">
                    <button class="font-medium text-garden underline underline-offset-4">Generate private edits</button>
                </form>
            @endif
            @if (!empty($result['llms_comparison']))
                <x-competitor-llms-comparison :comparison="$result['llms_comparison']" />
            @endif
            @if ($result && $result['samples'])
                @php
                    $shared = $result['samples']['shared']['terms'] ?? [];
                    $missing = $result['samples']['missing']['terms'] ?? [];
                    $retrieved = collect($result['samples'])->pluck('retrieved')->filter()->unique()->implode(', ');
                    $evidence = \Illuminate\Support\Arr::only($result, ['location', 'language', 'samples', 'pages']);
                @endphp
                <p class="text-sm text-ink/65">Estimated {{ $result['location'] === 2826 ? 'UK' : 'location '.$result['location'] }} Google positions · {{ strtoupper($result['language']) }} · Retrieved {{ $retrieved }}</p>
                @if ($shared)
                    <table class="w-full table-fixed text-left text-sm">
                        <caption class="sr-only">Shared Google rankings, up to eight sampled terms</caption>
                        <thead><tr class="border-b border-ink/15 text-ink/65"><th scope="col" class="w-1/2 py-2 font-medium">Search term</th><th scope="col" class="py-2 text-right font-medium">Competitor</th><th scope="col" class="py-2 text-right font-medium">Your site</th></tr></thead>
                        <tbody>@foreach (array_slice($shared, 0, 8) as $row)
                            <tr class="border-b border-ink/10"><th scope="row" class="py-2 pr-2 font-normal wrap-anywhere">{{ $row['term'] }}</th><td class="text-right tabular-nums">{{ $row['competitor']['position'] }}</td><td class="text-right tabular-nums">{{ $row['own']['position'] }}</td></tr>
                        @endforeach</tbody>
                    </table>
                @elseif (isset($result['samples']['shared']))
                    <p class="text-sm">No terms returned in the shared sample.</p>
                @endif
                @if ($missing)
                    <p class="max-w-[65ch] text-sm text-ink/75">Only the competitor appeared for {{ count($missing) }} sampled {{ str('term')->plural(count($missing)) }}, including {{ collect($missing)->take(3)->pluck('term')->map(fn ($name) => '“'.$name.'”')->implode(', ') }}.</p>
                @endif
                <a href="data:application/json;base64,{{ base64_encode(json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) }}" download="{{ $comparison->domain }}-comparison.json" class="w-fit text-sm text-garden underline underline-offset-4">Download all rankings and page evidence</a>
                @if ($result['contentStatus'] === 'unavailable')<p class="text-sm">Content analysis was unavailable.</p>@endif
                @forelse ($result['cases'] as $case)
                    @php
                        $term = $case['term'];
                        $ranked = $term['own']['url'] ?? null;
                        $target = $case['own_url'];
                        $fieldId = 'comparison-prompt-'.$comparison->id.'-'.$loop->index;
                    @endphp
                    <section id="{{ $fieldId }}-section" aria-labelledby="{{ $fieldId }}-title" class="grid min-w-0 gap-3 border-t border-ink/10 py-4">
                        <h4 id="{{ $fieldId }}-title" class="text-xl font-medium tracking-tight">{{ $term['term'] }}</h4>
                        <dl class="grid gap-2 text-sm">
                            @foreach (['Competitor' => $term['competitor'], 'Your ranking' => $term['own']] as $label => $ranking)
                                <div class="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-2">
                                    <dt class="text-ink/65">{{ $label }}</dt>
                                    <dd>@if ($ranking)<span class="font-medium">#{{ $ranking['position'] }}</span>
                                        @if ($ranking['url'])<a href="{{ $ranking['url'] }}" class="ml-1 wrap-anywhere underline decoration-ink/25 underline-offset-4">{{ parse_url($ranking['url'], PHP_URL_PATH) ?: '/' }}</a>@endif
                                    @else Unobserved in sample @endif</dd>
                                </div>
                            @endforeach
                            <div class="grid grid-cols-[6.5rem_minmax(0,1fr)] items-baseline gap-2 rounded-lg bg-lichen px-3 py-3">
                                <dt class="font-medium">Page to improve</dt>
                                <dd>@if ($target)<a href="{{ $target }}" class="font-medium wrap-anywhere text-garden underline underline-offset-4">{{ parse_url($target, PHP_URL_PATH) ?: '/' }}</a>@else No confirmed match @endif</dd>
                            </div>
                        </dl>
                        @if ($target && $target !== $ranked && !empty($result['pages'][$target]['title']))
                            <p class="text-sm text-ink/75">Page title: {{ $result['pages'][$target]['title'] }}</p>
                        @endif
                        @foreach (array_slice($case['signals'], 1) as $signal)<p class="max-w-[65ch] text-sm text-ink/75">{{ $signal }}</p>@endforeach
                        @if (!empty($case['target_check']))
                            <p class="max-w-[65ch] text-sm text-ink/75">{{ $case['target_check'] }}</p>
                        @endif
                        @if ($case['gap'])
                            <p class="max-w-[65ch] text-base">{{ $case['gap'] }}</p>
                        @elseif ($result['contentStatus'] !== 'unavailable' && $result['gaps_analysed'])
                            <p class="text-sm text-ink/65">No specific content gap was confirmed from the available page text.</p>
                        @endif
                        @if ($privateEdits && !empty($case['prompt']))
                            <div data-competitor-prompt class="grid gap-2">
                                <label for="{{ $fieldId }}" class="font-medium">Private edit prompt</label>
                                <textarea id="{{ $fieldId }}" readonly rows="5" class="w-full rounded-lg border border-ink/20 p-3 text-sm">{{ $case['prompt'] }}</textarea>
                                <div class="flex flex-wrap items-center gap-x-5">
                                    <button type="button" data-copy-comparison hidden class="min-h-11 rounded-full border border-ink/20 px-4 text-sm font-medium hover:bg-lichen" aria-label="Copy prompt for {{ $term['term'] }}">Copy prompt</button>
                                    <a class="inline-flex min-h-11 items-center text-sm text-garden underline underline-offset-4" href="data:text/plain;charset=utf-8;base64,{{ base64_encode($case['prompt']) }}" download="{{ str($term['term'])->slug() }}-prompt.txt">Download prompt</a>
                                    <span role="status" class="text-sm" data-copy-status></span>
                                </div>
                            </div>
                        @endif
                    </section>
                @empty
                    <p class="text-sm text-ink/65">No competitor lead with a page to compare in this sample.</p>
                @endforelse
            @endif
        </article>
    @endforeach
</section>
@if ($privateEdits)
<script>
    document.querySelectorAll('[data-competitor-prompt]').forEach(panel => {
        const button = panel.querySelector('[data-copy-comparison]');
        const field = panel.querySelector('textarea');
        const status = panel.querySelector('[data-copy-status]');
        button.hidden = false;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(field.value);
                status.textContent = 'Prompt copied.';
            } catch {
                field.hidden = false;
                field.focus();
                field.select();
                status.textContent = 'Prompt selected. Use your device’s copy command.';
            }
        });
    });
</script>
@endif
