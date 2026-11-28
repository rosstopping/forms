@props(['comparison'])
<section class="grid min-w-0 gap-3 rounded-lg border p-4">
    <h4 class="text-lg font-semibold">Topics listed in llms.txt</h4>
    <p class="text-sm">These files show which pages each site presents to AI tools. Search rankings and mentions in AI answers need separate checks.</p>
    <div class="grid gap-4 sm:grid-cols-2">
        @foreach (['competitor' => 'Competitor', 'own' => 'Your site'] as $key => $label)
            @php($file = $comparison[$key])
            <div class="min-w-0 space-y-2">
                <p class="font-medium">{{ $label }} · <a class="break-all underline" href="{{ $file['url'] }}" rel="nofollow noreferrer">{{ parse_url($file['url'], PHP_URL_HOST) }}/llms.txt</a></p>
                @if ($file['status'] === 'found')
                    @if ($file['summary'])<p class="text-sm">{{ $file['summary'] }}</p>@endif
                    @if ($file['links'])
                        <p class="text-sm">First listed pages on this domain</p>
                        <ol class="list-decimal space-y-1 pl-5 text-sm">
                            @foreach ($file['links'] as $page)
                                <li><a class="break-words underline" href="{{ $page['url'] }}" rel="nofollow noreferrer">{{ $page['title'] }}</a>@if ($page['section']) ({{ $page['section'] }})@endif
                                    @if ($page['note'])<span class="block">{{ $page['note'] }}</span>@endif
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <p class="text-sm">The file contains no recognised page links on this domain.</p>
                    @endif
                @elseif ($file['status'] === 'missing')
                    <p class="text-sm">No file found at this address.</p>
                @elseif ($file['status'] === 'invalid')
                    <p class="text-sm">This address returned something other than a readable llms.txt directory.</p>
                @else
                    <p class="text-sm">Sitewell couldn’t check this file.</p>
                @endif
            </div>
        @endforeach
    </div>
    @if (!empty($comparison['competitor']['declared_topics']))
        <p class="font-medium">Searches and AI questions the competitor names</p>
        <ul class="list-disc space-y-2 pl-5 text-sm">
            @foreach ($comparison['competitor']['declared_topics'] as $topic)
                <li>{{ $topic }}
                    @if ($match = $comparison['topic_matches'][$topic] ?? null)
                        <span class="block">Your directory lists <a class="underline" href="{{ $match['url'] }}">{{ $match['title'] }}</a>. Review it for this topic.</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if ($comparison['competitor']['comparisons'])
        <p class="font-medium">Competitor comparison pages</p>
        <ul class="list-disc space-y-1 pl-5 text-sm">
            @foreach ($comparison['competitor']['comparisons'] as $page)
                <li><a class="underline" href="{{ $page['url'] }}" rel="nofollow noreferrer">{{ $page['title'] }}</a></li>
            @endforeach
        </ul>
    @endif
    @if ($comparison['recommendations'])
        <p class="font-medium">Topics to review on your site</p>
        <ul class="list-disc space-y-2 pl-5 text-sm">
            @foreach ($comparison['recommendations'] as $review)
                <li>@if ($review['keyword'])The competitor page ranks for “{{ $review['keyword'] }}” in this sample. @endif
                    For <a class="underline" href="{{ $review['source'] }}" rel="nofollow noreferrer">{{ $review['topic'] }}</a>,
                    @if ($review['target'])
                        check whether <a class="break-all underline" href="{{ $review['target'] }}">{{ $review['target'] }}</a> answers the buyer’s question.
                    @else
                        check whether an existing page answers this question for your customers.
                    @endif
                    @if ($comparison['own']['status'] === 'found' || $comparison['own']['status'] === 'missing')
                        If it does, consider listing that page in your llms.txt.
                    @endif
                    @if ($review['question'])
                        <span class="block">Suggested AI question to test: {{ $review['question'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
