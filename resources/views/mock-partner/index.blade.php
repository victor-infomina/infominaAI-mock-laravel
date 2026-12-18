<x-layout title="Mock Partner">
    <div class="mx-auto max-w-4xl px-6 py-12">
        <div class="mb-10">
            <p class="eyebrow text-ink/40">AIExe SSO · Option B</p>
            <h1 class="mt-1 font-mono text-2xl font-bold">Mock Partner</h1>
            <p class="mt-2 max-w-2xl text-sm text-ink/60">
                Pick an AIExe environment and a mock user, then go to AIExe. AIExe sends the browser back to the handler below,
                which signs the login-link request and forwards you to the AIExe login URL. Use only the keys of a test Partner.
            </p>
        </div>

        @if (count($problems) > 0)
            <div class="folder-card mb-8 mt-8">
                <div class="folder-card__tab">Configuration problems</div>
                <div class="folder-card__body">
                    <ul class="font-mono text-sm text-stamp">
                        @foreach ($problems as $name => $reason)
                            <li>{{ $name }}: {{ $reason }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif

        @if (count($targets) === 0)
            <p class="mb-8 text-sm text-stamp">No AIExe environments are configured.</p>
        @else
            <div class="folder-card mb-12 mt-8">
                <div class="folder-card__tab">Sign in to AIExe</div>
                <div class="folder-card__body">
                    <form method="POST" action="{{ route('mock-partner.go') }}" class="space-y-5">
                        @csrf
                        <div class="flex flex-wrap items-end gap-5">
                            <div class="min-w-[200px]">
                                <label for="target" class="field-label">AIExe environment</label>
                                <select name="target" id="target" class="input">
                                    @foreach ($targets as $name => $target)
                                        <option value="{{ $name }}" @selected(old('target') === $name)>{{ $target['label'] }} ({{ $name }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="min-w-[200px]">
                                <label for="user" class="field-label">Mock user</label>
                                <select name="user" id="user" class="input">
                                    @foreach ($users as $key => $user)
                                        <option value="{{ $key }}" @selected(old('user') === $key)>{{ $key }} — {{ $user['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <fieldset>
                            <legend class="field-label">Switches</legend>
                            <div class="flex flex-wrap gap-5">
                                @foreach ($switches as $switch)
                                    <label class="flex items-center gap-2 font-mono text-xs text-ink/70">
                                        <input type="checkbox" name="switches[]" value="{{ $switch }}" class="accent-wire" @checked(in_array($switch, old('switches', []), true))>
                                        {{ $switch }}
                                    </label>
                                @endforeach
                            </div>
                            <p class="mt-2 text-xs text-ink/45">use_changed_email applies to mover only.</p>
                        </fieldset>
                        <button type="submit" class="btn-primary">Go to AIExe</button>
                    </form>
                    @if ($errors->any())
                        <ul class="mt-3 text-sm text-stamp">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        @endif

        <div class="folder-card">
            <div class="folder-card__tab">Handler URL to register in AIExe</div>
            <div class="folder-card__body">
                <p class="break-all font-mono text-sm">{{ $handlerUrl }}</p>
            </div>
        </div>
    </div>
</x-layout>
