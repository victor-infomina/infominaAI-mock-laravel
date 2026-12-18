<x-layout title="Mock Partner result">
    <div class="mx-auto max-w-3xl px-6 py-12">
        <div class="folder-card mb-10 mt-8">
            <div class="folder-card__tab">Mock Partner · login-link</div>
            <div class="folder-card__body">
                <h1 class="font-mono text-xl font-bold">{{ $message }}</h1>
                @if ($targetLabel !== null)
                    <dl class="mt-4 font-mono text-sm">
                        <div class="flex flex-wrap gap-3 py-1"><dt class="w-32 shrink-0 text-ink/45">Target</dt><dd>{{ $targetLabel }}</dd></div>
                        <div class="flex flex-wrap gap-3 py-1"><dt class="w-32 shrink-0 text-ink/45">Mock user</dt><dd>{{ $userKey }}</dd></div>
                        <div class="flex flex-wrap gap-3 py-1"><dt class="w-32 shrink-0 text-ink/45">HTTP status</dt><dd>{{ $status ?? '—' }}</dd></div>
                        <div class="flex flex-wrap gap-3 py-1"><dt class="w-32 shrink-0 text-ink/45">AIExe code</dt><dd>{{ $code ?? '—' }}</dd></div>
                        <div class="flex flex-wrap gap-3 py-1"><dt class="w-32 shrink-0 text-ink/45">Support ref</dt><dd>{{ $supportRef ?? '—' }}</dd></div>
                    </dl>
                @endif
            </div>
        </div>
        <p><a href="{{ route('mock-partner.index') }}" class="eyebrow text-ink/40 hover:text-wire">→ Back to the mock portal</a></p>
    </div>
</x-layout>
