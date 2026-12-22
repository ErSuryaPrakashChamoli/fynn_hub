@php
    $platform = $account->platform;
    $source = fn ($source, $day): string => ucfirst($source->describe($platform)).', '.$day->format('d M Y');
    $number = fn (?int $value): string => $value === null ? '—' : number_format($value);
@endphp
<div class="space-y-6 text-sm">
    <dl class="grid grid-cols-2 gap-4 sm:grid-cols-3">
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Followers</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ $number($summary['followers']) }}</dd>
            @if ($summary['followers'] !== null)
                <dd class="text-xs text-gray-500 dark:text-gray-400">
                    @if ($summary['followers_change'] !== null)
                        {{ $summary['followers_change'] >= 0 ? '+' : '' }}{{ number_format($summary['followers_change']) }} in 30 days ·
                    @endif
                    {{ $source($summary['followers_source'], $summary['followers_as_of']) }}
                </dd>
            @endif
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Posts published</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ number_format($summary['posts']) }}</dd>
            <dd class="text-xs text-gray-500 dark:text-gray-400">{{ number_format($summary['measured']) }} with figures</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Reach of those posts</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ $number($summary['reach']) }}</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Views</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ $number($summary['views']) }}</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Engagement</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ $number($summary['engagements']) }}</dd>
            <dd class="text-xs text-gray-500 dark:text-gray-400">Likes and reactions, comments, shares and saves</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Engagement per post</dt>
            <dd class="text-lg font-semibold tabular-nums">{{ $summary['average_engagement'] === null ? '—' : number_format($summary['average_engagement'], 1) }}</dd>
        </div>
    </dl>

    @if ($summary['as_of'] !== null)
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Post figures are the newest kept for each post:
            {{ implode(' and ', array_map(fn ($kind) => $kind->describe($platform), $summary['sources'])) }}; latest {{ $summary['as_of']->format('d M Y') }}.
        </p>
    @endif

    @if ($summary['top'] !== [])
        <div>
            <h3 class="mb-2 font-medium">Best posts by engagement</h3>
            <table class="fh-table">
                <thead>
                    <tr>
                        <th>Post</th>
                        <th class="text-end">Engagement</th>
                        <th class="text-end">Reach</th>
                        <th>Figures</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($summary['top'] as $post)
                        <tr>
                            <td>
                                {{ $post['publication']->contentItem?->title ?? 'Post' }}
                                <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $post['publication']->published_at->setTimezone(\App\Support\Tenancy\TenantContext::timezone())->format('d M') }}</span>
                            </td>
                            <td class="text-end tabular-nums">{{ $number($post['engagements']) }}</td>
                            <td class="text-end tabular-nums">{{ $number($post['reach']) }}</td>
                            <td class="text-xs text-gray-500 dark:text-gray-400">{{ $source($post['source'], $post['as_of']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif ($summary['posts'] > 0)
        <p class="text-gray-500 dark:text-gray-400">No figures yet for these posts. Record them from each post's actions, or connect the account for automatic posting so they are read every night.</p>
    @else
        <p class="text-gray-500 dark:text-gray-400">Nothing was published on this account in the last 30 days.</p>
    @endif
</div>
