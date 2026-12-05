@php
    $platformLabel = fn (string $p) => match ($p) {
        'ios' => 'iOS',
        'android' => 'Android',
        'web' => 'Web',
        default => ucfirst($p),
    };

    $verdict = [
        'required' => ['label' => 'Update required', 'class' => 'bg-red-100 text-red-700'],
        'optional' => ['label' => 'Update offered', 'class' => 'bg-amber-100 text-amber-700'],
        'none'     => ['label' => 'Up to date', 'class' => 'bg-green-100 text-green-700'],
    ];
@endphp

<div>
    <header class="border-b border-gray-200 bg-white">
        <div class="px-6 py-5 sm:px-8">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-xl font-bold text-gray-800">Mobile Apps</h2>
                    <p class="mt-0.5 text-sm text-gray-500">
                        The two native apps: who has signed in from them, on which versions, how many devices can receive a push, and the Business app's update policy.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('delivery-tests.index', ['tab' => 'push']) }}" wire:navigate
                       class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-medium text-gray-700 transition hover:bg-gray-50">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" /></svg>
                        Send a test push
                    </a>
                    <a href="{{ route('platform-settings.index', ['group' => 'mobile_app']) }}" wire:navigate
                       class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs font-medium text-gray-700 transition hover:bg-gray-50">
                        Open in Settings
                    </a>
                </div>
            </div>
        </div>
    </header>

    <main class="px-4 py-6 sm:px-8 sm:py-8">
        <div class="space-y-6">
            @if ($statusMessage)
                <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ $statusMessage }}</div>
            @endif

            @if ($errorMessage)
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errorMessage }}</div>
            @endif

            {{-- One card per app --}}
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                @foreach ($apps as $key => $app)
                    <section class="sessions-table-wrap" wire:key="app-{{ $key }}">
                        <div class="border-b border-gray-100 bg-white px-5 py-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 class="text-base font-bold text-gray-900">{{ $app['name'] }}</h3>
                                    <p class="mt-0.5 text-xs text-gray-500">{{ $app['audience'] }} &middot; {{ $app['description'] }}</p>
                                    <p class="mt-1 font-mono text-[11px] text-gray-400">{{ $app['android_package'] }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if ($app['store']['android'])
                                        <a href="{{ $app['store']['android'] }}" target="_blank" rel="noopener noreferrer"
                                           class="rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-100">Google Play ↗</a>
                                    @endif
                                    @if ($app['store']['ios'])
                                        <a href="{{ $app['store']['ios'] }}" target="_blank" rel="noopener noreferrer"
                                           class="rounded-full border border-gray-200 bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-gray-700 hover:bg-gray-100">App Store ↗</a>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-3 px-5 py-4 sm:grid-cols-4">
                            <div class="rounded-lg border border-gray-200 bg-white p-3">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Signed-in installs</p>
                                <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ number_format($app['installs']['total']) }}</p>
                                <p class="mt-0.5 text-[11px] text-gray-500">{{ number_format($app['installs']['ios']) }} iOS &middot; {{ number_format($app['installs']['android']) }} Android</p>
                            </div>
                            <div class="rounded-lg border border-gray-200 bg-white p-3">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Active, {{ $activeDays }} days</p>
                                <p class="mt-1 text-2xl font-bold tabular-nums text-green-700">{{ number_format($app['installs']['active']) }}</p>
                                <p class="mt-0.5 text-[11px] text-gray-500">authenticated app use</p>
                            </div>
                            <div class="rounded-lg border border-gray-200 bg-white p-3">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Push devices</p>
                                <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ number_format($app['push']['total']) }}</p>
                                <p class="mt-0.5 text-[11px] text-gray-500">
                                    @forelse ($app['push']['by_device'] as $device => $n)
                                        {{ number_format($n) }} {{ $platformLabel((string) $device) }}@if (! $loop->last) &middot; @endif
                                    @empty
                                        no active subscriptions
                                    @endforelse
                                </p>
                            </div>
                            <a href="{{ route('sessions.index', ['surface' => $app['surface']]) }}" wire:navigate
                               class="rounded-lg border border-gray-200 bg-white p-3 transition hover:border-sidebar">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">API sessions</p>
                                <p class="mt-1 text-2xl font-bold tabular-nums text-gray-900">{{ number_format($app['sessions']['total']) }}</p>
                                <p class="mt-0.5 text-[11px] text-gray-500">{{ number_format($app['sessions']['recent']) }} used in {{ $recentDays }} days &middot; view</p>
                            </a>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 border-t border-gray-100 px-5 py-3 text-xs">
                            <span class="font-semibold text-gray-700">OneSignal</span>
                            @if ($app['push']['configured'])
                                <span class="rounded-full bg-green-100 px-2 py-0.5 text-[11px] font-bold text-green-700">Credentials configured</span>
                            @else
                                <span class="rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-bold text-red-700">Not configured</span>
                                <span class="text-gray-500">— set this app's app id and REST key in the server environment, or pushes cannot be sent.</span>
                            @endif
                        </div>

                        <div class="border-t border-gray-100">
                            <div class="flex items-center justify-between px-5 pt-4 pb-2">
                                <h4 class="text-sm font-semibold text-gray-900">Versions in use</h4>
                                <span class="text-[11px] text-gray-500">installs used in the last {{ $versionDays }} days</span>
                            </div>

                            @if ($app['versions'] === [])
                                <p class="px-5 pb-5 text-sm text-gray-500">No authenticated app use recorded yet.</p>
                            @else
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-[11px] uppercase tracking-wide text-gray-500">
                                            <th class="px-5 py-2 font-semibold">Platform</th>
                                            <th class="px-3 py-2 font-semibold">Version</th>
                                            <th class="px-3 py-2 text-right font-semibold">Installs</th>
                                            @if ($app['has_update_policy'])
                                                <th class="px-5 py-2 text-right font-semibold">Against policy</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        @foreach ($app['versions'] as $row)
                                            <tr wire:key="ver-{{ $key }}-{{ $row['platform'] }}-{{ $row['version'] }}">
                                                <td class="px-5 py-2 text-gray-700">{{ $platformLabel($row['platform']) }}</td>
                                                <td class="px-3 py-2 font-mono text-xs text-gray-800">{{ $row['version'] }}</td>
                                                <td class="px-3 py-2 text-right tabular-nums text-gray-900">{{ number_format($row['installs']) }}</td>
                                                @if ($app['has_update_policy'])
                                                    <td class="px-5 py-2 text-right">
                                                        @if ($row['update'] && isset($verdict[$row['update']]))
                                                            <span class="rounded-full px-2 py-0.5 text-[11px] font-bold {{ $verdict[$row['update']]['class'] }}">{{ $verdict[$row['update']]['label'] }}</span>
                                                        @else
                                                            <span class="text-[11px] text-gray-400">—</span>
                                                        @endif
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>

                        @unless ($app['has_update_policy'])
                            <div class="border-t border-gray-100 px-5 py-3 text-xs text-gray-500">
                                No server-side update policy for this app yet: it does not ask the server for a version check on launch, so a minimum version cannot be enforced from here.
                            </div>
                        @endunless
                    </section>
                @endforeach
            </div>

            {{-- Update policy: Business app --}}
            <section class="sessions-table-wrap">
                <div class="border-b border-gray-100 bg-white px-5 py-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-gray-900">Bookboll Business — update policy</h3>
                            <p class="mt-0.5 text-xs text-gray-500">
                                Read by the app on every launch (<span class="font-mono">GET /api/admin-app/version</span>). Below the minimum a build shows only the update screen; between minimum and latest it offers an update once. Per platform, because the stores go live at different times.
                            </p>
                        </div>
                        @if ($policyDirty > 0)
                            <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold uppercase text-amber-700">{{ $policyDirty }} unsaved</span>
                        @endif
                    </div>
                </div>

                <div class="divide-y divide-gray-100">
                    @foreach ($policyFields as $key => $def)
                        @php
                            $field = 'policy.'.$key;
                            $isDirty = ($policy[$key] ?? null) !== ($policyOriginal[$key] ?? null);
                        @endphp
                        <div class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start sm:justify-between" wire:key="policy-{{ $key }}">
                            <div class="min-w-0 sm:w-1/2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="text-sm font-semibold text-gray-900">{{ $def['label'] }}</p>
                                    @if ($isDirty)
                                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold uppercase text-amber-700">Unsaved</span>
                                    @endif
                                </div>
                                <p class="mt-0.5 font-mono text-[11px] text-gray-400">{{ $key }}</p>
                                @if ($def['help'])
                                    <p class="mt-1 text-xs text-gray-500">{{ $def['help'] }}</p>
                                @endif
                            </div>

                            <div class="sm:w-1/2 sm:max-w-sm">
                                @if ($def['input'] === 'boolean')
                                    <label class="inline-flex cursor-pointer items-center gap-2.5">
                                        <input type="checkbox" wire:model.live="policy.{{ $key }}"
                                               class="h-5 w-5 rounded border-gray-300 text-sidebar focus:ring-sidebar" />
                                        <span class="text-sm text-gray-700">{{ ($policy[$key] ?? false) ? 'Enabled' : 'Disabled' }}</span>
                                    </label>
                                @elseif ($def['input'] === 'textarea')
                                    <textarea wire:model.live.debounce.500ms="policy.{{ $key }}" rows="3" class="input-brand"></textarea>
                                @else
                                    <input type="{{ $def['input'] === 'url' ? 'url' : 'text' }}"
                                           wire:model.live.debounce.500ms="policy.{{ $key }}"
                                           placeholder="{{ $def['input'] === 'url' ? 'https://' : '' }}"
                                           class="input-brand{{ $def['input'] === 'url' ? '' : ' font-mono' }}" />
                                @endif

                                @error($field)
                                    <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-gray-50 px-5 py-3">
                    <p class="text-xs text-gray-500">
                        Saved values apply to the next launch of every Business app. Each save is written to the activity log.
                    </p>
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="discardChanges"
                                @disabled($policyDirty === 0)
                                class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">
                            Discard
                        </button>
                        <button type="button" wire:click="save"
                                @disabled($policyDirty === 0)
                                class="btn-brand disabled:cursor-not-allowed disabled:opacity-50">
                            Save policy
                        </button>
                    </div>
                </div>
            </section>

            {{-- Preview against the saved policy --}}
            <section class="sessions-table-wrap">
                <div class="border-b border-gray-100 bg-white px-5 py-4">
                    <h3 class="text-sm font-semibold text-gray-900">What would a build be told?</h3>
                    <p class="mt-0.5 text-xs text-gray-500">Type a platform and version to see the answer the app would get from the SAVED policy — the same check the app runs on launch.</p>
                </div>
                <div class="flex flex-col gap-4 px-5 py-4 sm:flex-row sm:items-end">
                    <div>
                        <label for="previewPlatform" class="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">Platform</label>
                        <select id="previewPlatform" wire:model.live="previewPlatform" class="input-brand min-w-[10rem]">
                            <option value="android">Android</option>
                            <option value="ios">iOS</option>
                        </select>
                    </div>
                    <div>
                        <label for="previewVersion" class="mb-1 block text-xs font-medium uppercase tracking-wide text-gray-500">App version</label>
                        <input id="previewVersion" type="text" wire:model.live.debounce.400ms="previewVersion" placeholder="2.1.0" class="input-brand min-w-[10rem] font-mono" />
                    </div>
                    <div class="flex-1 text-sm">
                        @if ($preview)
                            <span class="rounded-full px-2.5 py-1 text-xs font-bold {{ $verdict[$preview['update']]['class'] ?? 'bg-gray-100 text-gray-700' }}">
                                {{ $verdict[$preview['update']]['label'] ?? $preview['update'] }}
                            </span>
                            <span class="ml-2 text-xs text-gray-500">
                                minimum {{ $preview['min_version'] ?: '—' }} &middot; latest {{ $preview['latest_version'] ?: '—' }}
                                @if ($preview['update'] !== 'none' && $preview['store_url'])
                                    &middot; sends people to <a href="{{ $preview['store_url'] }}" target="_blank" rel="noopener noreferrer" class="underline">the store</a>
                                @endif
                            </span>
                        @elseif (trim($previewVersion) !== '')
                            <span class="text-xs text-red-600">Versions are digits and dots only, like 2.1.0.</span>
                        @else
                            <span class="text-xs text-gray-400">Waiting for a version…</span>
                        @endif
                    </div>
                </div>
            </section>
        </div>
    </main>
</div>
