{{--
    Client area tab for servers sold through the VeloRDP extension. White
    label: it never names VeloRDP and never shows prices. Classes follow
    Paymenter's default theme.
--}}
@php
    $ip = $server['ip'] ?? null;
    $port = $server['port'] ?? null;
    $resources = $server['resources'] ?? null;
@endphp
<div class="flex flex-col gap-4">
    @if (is_array($notice) && !empty($notice['text']))
        <div role="status" class="rounded-lg border px-4 py-3 text-sm {{ !empty($notice['ok']) ? 'border-green-500/30 bg-green-500/10' : 'border-red-500/30 bg-red-500/10' }}">
            {{ $notice['text'] }}
        </div>
    @endif
    @if ($error)
        <div role="status" class="rounded-lg border border-yellow-500/30 bg-yellow-500/10 px-4 py-3 text-sm">{{ $error }}</div>
    @endif
    @if ($setupPending)
        <div role="status" class="rounded-lg border border-neutral bg-background-secondary px-4 py-3 text-sm">
            Your server is being set up. This usually takes a few minutes. Refresh this page to see its address and controls;
            nothing else is needed from you.
        </div>
    @endif
    @if ($reinstallRunning)
        <div role="status" class="rounded-lg border border-neutral bg-background-secondary px-4 py-3 text-sm">
            A reinstall is running. It takes a few minutes. Your new root password appears below when it is done.
        </div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        <div class="rounded-lg border border-neutral bg-background-secondary p-4">
            <h3 class="mb-3 text-lg font-semibold">Server</h3>
            <dl class="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-x-4 gap-y-2 text-sm">
                <dt class="text-base/70">Status</dt>
                <dd class="font-medium">{{ $stateLabel }}</dd>

                @if ($ip)
                    <dt class="text-base/70">IP address</dt>
                    <dd><code class="break-all">{{ $ip }}</code></dd>
                    @if ($port)
                        <dt class="text-base/70">SSH port</dt>
                        <dd><code>{{ $port }}</code></dd>
                    @endif
                    <dt class="text-base/70">Connect</dt>
                    <dd><code class="break-all">ssh {{ $port ? '-p ' . $port . ' ' : '' }}root{{ '@' }}{{ $ip }}</code></dd>
                @endif

                @if (!empty($server['os']))
                    <dt class="text-base/70">Operating system</dt>
                    <dd>{{ $server['os'] }}</dd>
                @endif

                @if (is_array($resources) && !empty($resources['vcpu']))
                    <dt class="text-base/70">Resources</dt>
                    <dd>
                        {{ $resources['vcpu'] }} vCPU
                        @if (!empty($resources['ramGb'])), {{ $resources['ramGb'] }} GB RAM @endif
                        @if (!empty($resources['storageGb'])), {{ $resources['storageGb'] }} GB disk @endif
                    </dd>
                @endif

                <dt class="text-base/70">Username</dt>
                <dd><code>root</code></dd>

                <dt class="text-base/70">Root password</dt>
                <dd>
                    @if ($password)
                        <div x-data="{ show: false, copied: false }" class="flex flex-wrap items-center gap-2">
                            <input :type="show ? 'text' : 'password'" type="password" readonly value="{{ $password }}" x-ref="pw"
                                   aria-label="Root password"
                                   class="w-44 rounded-md border border-neutral bg-background px-2 py-1 font-mono text-sm">
                            <button type="button" class="rounded-md border border-neutral px-2 py-1 text-xs" @click="show = !show" x-text="show ? 'Hide' : 'Show'">Show</button>
                            <button type="button" class="rounded-md border border-neutral px-2 py-1 text-xs"
                                    @click="navigator.clipboard.writeText($refs.pw.value); copied = true; setTimeout(() => copied = false, 1500)"
                                    x-text="copied ? 'Copied' : 'Copy'">Copy</button>
                        </div>
                    @elseif ($canManage)
                        <span class="text-base/70">Not stored here. A reinstall sets a new one and shows it on this page.</span>
                    @else
                        <span class="text-base/70">Not stored here.</span>
                    @endif
                </dd>
            </dl>
        </div>

        @if ($canManage)
            <div class="flex flex-col gap-4 rounded-lg border border-neutral bg-background-secondary p-4">
                <div>
                    <h3 class="mb-3 text-lg font-semibold">Power</h3>
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('extensions.servers.velordp.power', $service) }}">
                            @csrf
                            <input type="hidden" name="action" value="start">
                            <button type="submit" class="rounded-md bg-primary px-3 py-2 text-sm font-medium text-white">Start</button>
                        </form>
                        <form method="POST" action="{{ route('extensions.servers.velordp.power', $service) }}"
                              onsubmit="return confirm('Restart the server now? It is back in about a minute.');">
                            @csrf
                            <input type="hidden" name="action" value="reboot">
                            <button type="submit" class="rounded-md border border-neutral px-3 py-2 text-sm font-medium">Restart</button>
                        </form>
                        <form method="POST" action="{{ route('extensions.servers.velordp.power', $service) }}"
                              onsubmit="return confirm('Stop the server now? It stays off until you start it again. Your files are kept.');">
                            @csrf
                            <input type="hidden" name="action" value="stop">
                            <button type="submit" class="rounded-md border border-neutral px-3 py-2 text-sm font-medium">Stop</button>
                        </form>
                    </div>
                </div>

                @if (count($images) > 0 && !$reinstallRunning)
                    <form method="POST" action="{{ route('extensions.servers.velordp.reinstall', $service) }}" class="flex flex-col gap-3"
                          onsubmit="return confirm('Erase everything on this server and install the chosen system? This cannot be undone.');">
                        @csrf
                        <h3 class="text-lg font-semibold">Reinstall</h3>
                        <label class="flex flex-col gap-1 text-sm">
                            <span>Operating system</span>
                            <select name="os" required class="rounded-md border border-neutral bg-background px-2 py-2 text-sm">
                                @foreach ($images as $image)
                                    <option value="{{ $image['id'] }}" @selected(($server['os'] ?? '') === $image['id'])>{{ $image['label'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="confirm" value="1" required class="mt-1">
                            <span>I understand that everything on this server is erased.</span>
                        </label>
                        <p class="text-xs text-base/70">
                            It takes a few minutes. You can leave this page; the new root password shows here when it is done.
                        </p>
                        <div>
                            <button type="submit" class="rounded-md bg-red-600 px-3 py-2 text-sm font-medium text-white">Reinstall</button>
                        </div>
                    </form>
                @endif
            </div>
        @endif
    </div>
</div>
