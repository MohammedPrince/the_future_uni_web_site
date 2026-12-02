@extends('components.admin-layout')
@section('main-admin-content')
    @php
        $size = function ($bytes) {
            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            $i = 0;
            while ($bytes >= 1024 && $i < count($units) - 1) {
                $bytes /= 1024;
                $i++;
            }
            return number_format($bytes, $i === 0 ? 0 : 1) . ' ' . $units[$i];
        };
    @endphp

    <main class="content">

        @include('admin.partials.alerts')

        <div class="container-fluid p-0">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <h1 class="h3 mb-0">Database Backups</h1>
                @unless ($locked)
                    <form method="POST" action="{{ route('backups.lock') }}">
                        @csrf
                        <button class="btn btn-outline-secondary">Lock</button>
                    </form>
                @endunless
            </div>

            @if ($locked)
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Confirm your password</h5></div>
                    <div class="card-body">
                        <p>Database and email backups hold all the website data and everyone's mail. Enter your own admin
                            password. The page locks again after 15 minutes.</p>
                        <form method="POST" action="{{ route('backups.unlock') }}">
                            @csrf
                            <label for="password" class="form-label">Password</label>
                            <input type="password" id="password" name="password" class="form-control mb-3" style="max-width:420px"
                                autocomplete="current-password" required autofocus>
                            <button class="btn btn-primary">Open database backups</button>
                        </form>
                    </div>
                </div>
            @else
                @if (!$dirOk)
                    <div class="card border border-warning">
                        <div class="card-body">
                            <h5 class="card-title">Backup folder not found</h5>
                            <p class="mb-0">The folder <code>{{ $path }}</code> does not exist or the website cannot read it.
                                Set the right folder in <code>DB_BACKUPS_PATH</code> in the server <code>.env</code>, then press
                                <strong>Optimize</strong> in Server Tools.</p>
                        </div>
                    </div>
                @else
                    @if ($publicFolder && !$webProtected)
                        <div class="card border border-danger">
                            <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div>
                                    <h5 class="card-title text-danger mb-1">Anyone may be able to download these files</h5>
                                    <p class="mb-0">The folder is inside the public website folder and nothing blocks web access to it.
                                        Block it now. Better still, ask the host to keep backups outside <code>public_html</code>.</p>
                                </div>
                                <form method="POST" action="{{ route('backups.protect') }}">
                                    @csrf
                                    <button class="btn btn-danger">Block web access</button>
                                </form>
                            </div>
                        </div>
                    @endif

                    <div class="card">
                        <div class="card-header">
                            <h5 class="card-title mb-0">Files in <code>{{ $path }}</code></h5>
                            <p class="text-muted mb-0">
                                {{ count($files) }} file(s), {{ $size($totalSize) }} in total. Newest first.
                                @if ($webProtected)
                                    <span class="badge bg-success ms-1">Web access blocked</span>
                                @endif
                            </p>
                        </div>
                        <div class="card-body">
                            @include('admin.partials.backup_files', ['files' => $files, 'set' => 'db'])
                        </div>
                    </div>
                @endif

                {{-- Email backups --}}
                <div class="card" id="email-backups">
                    <div class="card-header">
                        <h5 class="card-title mb-0">Email backups in <code>{{ $emailPath }}</code></h5>
                        <p class="text-muted mb-0">
                            {{ count($emailFiles) }} file(s), {{ $size($emailTotal) }} in total.
                            Mail from <code>{{ $email['source'] }}</code> (without Trash, Junk and Spam).
                            @if ($email['freeDisk'] !== false && $email['freeDisk'] !== null)
                                Free disk space: {{ $size($email['freeDisk']) }}.
                            @endif
                            @if (count($emailFiles) && $emailProtected)
                                <span class="badge bg-success ms-1">Web access blocked</span>
                            @endif
                        </p>
                    </div>
                    <div class="card-body">
                        @if ($email['running'])
                            <div class="alert alert-info">
                                <strong>Backup running</strong> since {{ date('Y-m-d H:i', $email['running']['started'] ?? time()) }}:
                                {{ $email['running']['archive'] ?? '' }}. Large mailboxes can take a long time.
                                <a href="{{ route('backups.index') }}#email-backups">Reload</a> to check.
                            </div>
                        @elseif ($email['last'])
                            @php $last = $email['last']; $ok = ($last['code'] ?? 2) <= 1; @endphp
                            <div class="alert {{ $ok ? 'alert-success' : 'alert-danger' }}">
                                <strong>Last backup {{ $ok ? 'finished' : 'FAILED' }}</strong>
                                {{ isset($last['finished']) ? date('Y-m-d H:i', $last['finished']) : '' }}:
                                {{ $last['archive'] ?? '' }}
                                @isset($last['size']) ({{ $size($last['size']) }}) @endisset
                                @if (($last['code'] ?? 0) === 1)
                                    <br><small>Some mail arrived while it was being saved; that mail goes into the next backup.</small>
                                @elseif (!$ok && !empty($last['errors']))
                                    <pre class="mb-0 mt-2 small" style="white-space:pre-wrap">{{ \Illuminate\Support\Str::limit($last['errors'], 1500) }}</pre>
                                @endif
                            </div>
                        @endif

                        @if ($email['problem'] && !$email['running'])
                            <div class="alert alert-warning mb-3">{{ $email['problem'] }}</div>
                        @endif

                        <form method="POST" action="{{ route('backups.email') }}" class="d-flex flex-wrap align-items-center gap-3 mb-3"
                            onsubmit="return confirm(this.full.checked ? 'Start a FULL email backup (all mail)? It can be very large.' : 'Start an email backup now?')">
                            @csrf
                            <button class="btn btn-primary" @disabled($email['running'] || $email['problem'])>Back up email now</button>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="full" value="1" id="email-full" @checked(!$email['hasSnar'])>
                                <label class="form-check-label" for="email-full">Full backup (all mail, not only what is new)</label>
                            </div>
                        </form>
                        <p class="small text-muted">
                            The first backup saves all mail (<code>-full</code> in the name). After that, each backup saves only new and
                            changed mail, using <code>mail.snar</code> in the same folder. To restore, you need the last full backup and every
                            backup after it, so do not delete those. The folder is always blocked from the web, and only this account can read the files.
                        </p>

                        @include('admin.partials.backup_files', ['files' => $emailFiles, 'set' => 'email'])
                    </div>
                </div>

                <p class="text-muted small">Downloads, deletes and backups are recorded in <code>storage/logs/db-backups.log</code>.
                    Daily email backups by cron: <code>php {{ base_path('artisan') }} backup:email</code></p>
            @endif
        </div>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-backup-form]').forEach(function (form) {
                var all = form.querySelector('[data-check-all]');
                var boxes = Array.prototype.slice.call(form.querySelectorAll('.backup-check'));

                function update() {
                    var n = boxes.filter(function (b) { return b.checked; }).length;
                    form.querySelectorAll('[data-count]').forEach(function (el) { el.textContent = n; });
                    form.querySelectorAll('[data-needs-selection]').forEach(function (el) { el.disabled = n === 0; });
                    all.checked = n === boxes.length;
                    all.indeterminate = n > 0 && n < boxes.length;
                }

                all.addEventListener('change', function () {
                    boxes.forEach(function (b) { b.checked = all.checked; });
                    update();
                });
                boxes.forEach(function (b) { b.addEventListener('change', update); });

                // A row's own Delete button deletes only that file, not the ticked ones.
                form.querySelectorAll('[data-single]').forEach(function (btn) {
                    btn.addEventListener('click', function (event) {
                        if (event.defaultPrevented) {
                            return; // "Cancel" in the confirm box
                        }
                        boxes.forEach(function (b) { b.disabled = true; });
                        setTimeout(function () { boxes.forEach(function (b) { b.disabled = false; }); }, 1000);
                    });
                });

                update();
            });
        });
    </script>
@endsection
