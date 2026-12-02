{{-- File table with download / delete (Admin > Database Backups). Needs $files, $set ('db' | 'email'), $size. --}}
@if (empty($files))
    <p class="mb-0 text-muted">The folder is empty.</p>
@else
    <form method="POST" action="{{ route('backups.zip') }}" data-backup-form>
        @csrf
        <input type="hidden" name="set" value="{{ $set }}">
        <div class="d-flex flex-wrap gap-2 mb-3">
            <button type="submit" class="btn btn-primary" data-needs-selection>
                Download selected (<span data-count>0</span>)
            </button>
            <button type="submit" class="btn btn-danger" data-needs-selection
                formaction="{{ route('backups.delete') }}"
                onclick="return confirm('Delete the ' + this.form.querySelectorAll('.backup-check:checked').length + ' selected file(s)? This cannot be undone.')">
                Delete selected
            </button>
            <span class="flex-grow-1"></span>
            <button type="submit" class="btn btn-outline-primary" name="all" value="1">Download all ({{ count($files) }})</button>
            <button type="submit" class="btn btn-outline-danger" name="all" value="1"
                formaction="{{ route('backups.delete') }}"
                onclick="return confirm(@js('Delete ALL ' . count($files) . ' backup files? This cannot be undone.'))">
                Delete all
            </button>
        </div>

        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead>
                    <tr>
                        <th style="width:40px">
                            <input type="checkbox" class="form-check-input" data-check-all aria-label="Select all">
                        </th>
                        <th>File</th>
                        <th class="text-end">Size</th>
                        <th>Date</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($files as $file)
                        <tr>
                            <td>
                                <input type="checkbox" class="form-check-input backup-check" name="files[]"
                                    value="{{ $file['name'] }}" aria-label="Select {{ $file['name'] }}">
                            </td>
                            <td class="text-break">{{ $file['name'] }}</td>
                            <td class="text-end text-nowrap">{{ $size($file['size']) }}</td>
                            <td class="text-nowrap">{{ date('Y-m-d H:i', $file['modified']) }}</td>
                            <td class="text-end text-nowrap">
                                <a href="{{ route('backups.download', ['file' => $file['name']] + ($set === 'email' ? ['set' => 'email'] : [])) }}" class="btn btn-sm btn-info">Download</a>
                                <button type="submit" class="btn btn-sm btn-danger" name="files[]" value="{{ $file['name'] }}"
                                    formaction="{{ route('backups.delete') }}" formnovalidate
                                    data-single
                                    onclick="return confirm(@js('Delete ' . $file['name'] . '? This cannot be undone.'))">Delete</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </form>
@endif
