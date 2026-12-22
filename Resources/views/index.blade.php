@extends('layouts.app')

@section('title_full', __('My Storage'))

@section('content')
<div class="section-heading">
    {{ __('Online Storage') }} - {{ $targetUser->getFullName() }}
</div>

<div class="row-container">
    <div class="row">
        <div class="col-md-10 col-md-offset-1">
            @php
                $usedPct = $summary['user_limit'] > 0
                    ? min(100, (int) round(($summary['user_used'] / $summary['user_limit']) * 100))
                    : 100;
                $crumbs = $currentFolder !== '' ? explode('/', $currentFolder) : [];
                $accum = '';
            @endphp

            <div class="panel panel-info">
                <div class="panel-heading"><strong>{{ __('Live Storage Quota') }}</strong></div>
                <div class="panel-body">
                    <p style="margin-bottom: 6px;">
                        <strong>{{ __('Used:') }}</strong> {{ \Modules\UserDrive\Helpers\DriveHelper::formatBytes($summary['user_used']) }}
                        |
                        <strong>{{ __('Available:') }}</strong> {{ \Modules\UserDrive\Helpers\DriveHelper::formatBytes($summary['user_available']) }}
                        |
                        <strong>{{ __('HDD Free Space:') }}</strong> {{ \Modules\UserDrive\Helpers\DriveHelper::formatBytes($summary['disk_free']) }}
                        ({{ $summary['settings']['reserve_gb'] }} GB {{ __('reserved') }})
                    </p>
                    <p class="text-muted" style="font-size: 12px; margin-bottom: 8px;">
                        {{ __('Active storage path:') }} <code>{{ $summary['active_base_path'] }}/user_{{ $targetUser->id }}</code>
                    </p>
                    <div class="progress" style="margin-bottom: 0;">
                        <div class="progress-bar {{ $usedPct >= 90 ? 'progress-bar-danger' : 'progress-bar-primary' }}"
                             style="width: {{ $usedPct }}%; min-width: 2em;">
                            {{ $usedPct }}%
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading">
                    <strong>{{ __('Folder:') }}</strong>
                    <a href="{{ route('userdrive.index', ['user_id' => $targetUser->id]) }}">{{ __('Root') }}</a>
                    @foreach($crumbs as $part)
                        @php $accum = $accum !== '' ? $accum . '/' . $part : $part; @endphp
                        / <a href="{{ route('userdrive.index', ['user_id' => $targetUser->id, 'folder' => $accum]) }}">{{ $part }}</a>
                    @endforeach
                </div>
                <div class="panel-body">
                    <form method="POST" action="{{ route('userdrive.folder') }}" class="form-inline" style="margin-bottom: 12px;">
                        {{ csrf_field() }}
                        <input type="hidden" name="user_id" value="{{ $targetUser->id }}">
                        <input type="hidden" name="parent_folder" value="{{ $currentFolder }}">
                        <div class="form-group" style="margin-right: 8px;">
                            <input type="text" name="folder_name" class="form-control input-sm" placeholder="{{ __('New folder name') }}" required>
                        </div>
                        <button type="submit" class="btn btn-default btn-sm">
                            <i class="glyphicon glyphicon-folder-open"></i> {{ __('Create Folder') }}
                        </button>
                    </form>

                    <form method="POST" action="{{ route('userdrive.upload') }}" enctype="multipart/form-data" class="form-inline">
                        {{ csrf_field() }}
                        <input type="hidden" name="user_id" value="{{ $targetUser->id }}">
                        <input type="hidden" name="folder" value="{{ $currentFolder }}">
                        <div class="form-group" style="margin-right: 8px;">
                            <input type="file" name="drive_file" class="form-control input-sm" required>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="glyphicon glyphicon-upload"></i> {{ __('Upload Here') }}
                        </button>
                        <span class="help-block" style="display: inline-block; margin-left: 8px; margin-bottom: 0;">
                            {{ __('Max:') }} {{ $summary['settings']['max_file_mb'] }} MB
                        </span>
                    </form>
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading"><strong>{{ __('Folders & Files') }}</strong></div>
                <div class="table-responsive">
                    <table class="table table-striped table-bordered" style="margin-bottom: 0;">
                        <thead>
                            <tr>
                                <th>{{ __('Name') }}</th>
                                <th class="text-center" style="width: 12%;">{{ __('Size') }}</th>
                                <th style="width: 32%;">{{ __('Sharing') }}</th>
                                <th class="text-center" style="width: 18%;">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($folders as $folder)
                                <tr>
                                    <td>
                                        <i class="glyphicon glyphicon-folder-close"></i>
                                        <a href="{{ route('userdrive.index', ['user_id' => $targetUser->id, 'folder' => $folder['rel_path']]) }}">
                                            <strong>{{ $folder['name'] }}</strong>
                                        </a>
                                    </td>
                                    <td class="text-center text-muted">{{ __('Folder') }}</td>
                                    <td class="text-muted">-</td>
                                    <td class="text-center text-muted">-</td>
                                </tr>
                            @endforeach

                            @forelse($files as $file)
                                @php $existingShares = $fileShares[$file['rel_path']] ?? []; @endphp
                                <tr>
                                    <td><i class="glyphicon glyphicon-file"></i> {{ $file['name'] }}</td>
                                    <td class="text-center">{{ \Modules\UserDrive\Helpers\DriveHelper::formatBytes($file['size']) }}</td>
                                    <td>
                                        @foreach($existingShares as $sh)
                                            <span class="label label-default" style="display: inline-block; margin-bottom: 3px;">
                                                {{ $sh['recipient_name'] }}
                                            </span>
                                            <form method="POST" action="{{ route('userdrive.unshare') }}" style="display: inline;">
                                                {{ csrf_field() }}
                                                <input type="hidden" name="user_id" value="{{ $targetUser->id }}">
                                                <input type="hidden" name="folder" value="{{ $currentFolder }}">
                                                <input type="hidden" name="share_index" value="{{ $sh['index'] }}">
                                                <button type="submit" class="btn btn-link btn-xs" style="padding: 0 4px;">&times;</button>
                                            </form>
                                        @endforeach

                                        @if($canShare)
                                            <form method="POST" action="{{ route('userdrive.share') }}" class="form-inline" style="margin-top: 4px;">
                                                {{ csrf_field() }}
                                                <input type="hidden" name="user_id" value="{{ $targetUser->id }}">
                                                <input type="hidden" name="folder" value="{{ $currentFolder }}">
                                                <input type="hidden" name="rel_path" value="{{ $file['rel_path'] }}">
                                                <select name="shared_with_id" class="form-control input-sm" style="max-width: 165px;" required>
                                                    <option value="">{{ __('Share with...') }}</option>
                                                    @foreach($allUsers as $u)
                                                        @if((int) $u->id !== (int) $targetUser->id)
                                                            <option value="{{ $u->id }}">{{ $u->getFullName() }}{{ $u->isAdmin() ? ' [Admin]' : '' }}</option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                                <button type="submit" class="btn btn-xs btn-success">{{ __('Share') }}</button>
                                            </form>
                                        @elseif(empty($existingShares))
                                            <span class="text-muted">{{ __('Sharing disabled by admin') }}</span>
                                        @endif
                                    </td>
                                    </td>
                                    <td class="text-center">
                                        <a href="{{ route('userdrive.download', ['owner_id' => $targetUser->id, 'path' => $file['rel_path']]) }}"
                                           class="btn btn-xs btn-default">
                                            {{ __('Download') }}
                                        </a>
                                        <form method="POST" action="{{ route('userdrive.delete') }}" style="display: inline;">
                                            {{ csrf_field() }}
                                            <input type="hidden" name="user_id" value="{{ $targetUser->id }}">
                                            <input type="hidden" name="folder" value="{{ $currentFolder }}">
                                            <input type="hidden" name="rel_path" value="{{ $file['rel_path'] }}">
                                            <button type="submit" class="btn btn-xs btn-danger">{{ __('Delete') }}</button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                @if(empty($folders))
                                    <tr>
                                        <td colspan="4" class="text-center text-muted">{{ __('This folder is empty.') }}</td>
                                    </tr>
                                @endif
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="panel panel-success">
                <div class="panel-heading"><strong>{{ __('Shared With Me') }} ({{ count($sharedWithMe) }})</strong></div>
                <div class="table-responsive">
                    <table class="table table-bordered table-condensed" style="margin-bottom: 0;">
                        <thead>
                            <tr>
                                <th>{{ __('File') }}</th>
                                <th>{{ __('Shared By') }}</th>
                                <th class="text-center">{{ __('Size') }}</th>
                                <th class="text-center">{{ __('Download') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($sharedWithMe as $item)
                                <tr>
                                    <td>{{ $item['file_name'] }}</td>
                                    <td>{{ $item['owner_name'] }}</td>
                                    <td class="text-center">{{ \Modules\UserDrive\Helpers\DriveHelper::formatBytes($item['size']) }}</td>
                                    <td class="text-center">
                                        <a href="{{ route('userdrive.download', ['owner_id' => $item['owner_id'], 'path' => $item['rel_path']]) }}"
                                           class="btn btn-xs btn-primary">
                                            {{ __('Download') }}
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="text-center text-muted">{{ __('No files have been shared with you yet.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            @if($isAdmin)
                <form method="POST" action="{{ route('userdrive.settings') }}">
                    {{ csrf_field() }}
                    <div class="panel panel-warning">
                        <div class="panel-heading"><strong>{{ __('Admin HDD Path, Quotas & Sharing Permissions') }}</strong></div>
                        <div class="panel-body">
                            <div class="row">
                                <div class="col-sm-5">
                                    <div class="form-group">
                                        <label for="storage_path">{{ __('Mounted HDD Storage Path') }}</label>
                                        <input type="text" name="storage_path" id="storage_path" class="form-control input-sm"
                                               value="{{ $summary['settings']['storage_path'] ?? '/mnt/FLPStorage/freescout_drive' }}"
                                               placeholder="/mnt/FLPStorage/freescout_drive">
                                    </div>
                                </div>
                                <div class="col-sm-3">
                                    <div class="form-group">
                                        <label for="quota_mode">{{ __('Allocation Mode') }}</label>
                                        <select name="quota_mode" id="quota_mode" class="form-control input-sm">
                                            <option value="equal" {{ ($summary['settings']['quota_mode'] ?? 'equal') === 'equal' ? 'selected' : '' }}>{{ __('Equal Share') }}</option>
                                            <option value="shared" {{ ($summary['settings']['quota_mode'] ?? 'equal') === 'shared' ? 'selected' : '' }}>{{ __('Shared Pool') }}</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-sm-2">
                                    <div class="form-group">
                                        <label for="reserve_gb">{{ __('Reserve (GB)') }}</label>
                                        <input type="number" step="0.5" min="0" name="reserve_gb" id="reserve_gb"
                                               class="form-control input-sm" value="{{ $summary['settings']['reserve_gb'] }}">
                                    </div>
                                </div>
                                <div class="col-sm-2">
                                    <div class="form-group">
                                        <label for="max_file_mb">{{ __('Max File (MB)') }}</label>
                                        <input type="number" min="1" name="max_file_mb" id="max_file_mb"
                                               class="form-control input-sm" value="{{ $summary['settings']['max_file_mb'] }}">
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-bordered table-condensed">
                                    <thead>
                                        <tr>
                                            <th>{{ __('User / Admin') }}</th>
                                            <th class="text-center">{{ __('Used') }}</th>
                                            <th class="text-center">{{ __('Available') }}</th>
                                            <th class="text-center">{{ __('Allowed to Share') }}</th>
                                            <th class="text-center">{{ __('Browse') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($adminRows as $row)
                                            <tr>
                                                <td>{{ $row['name'] }}</td>
                                                <td class="text-center">{{ $row['used'] }}</td>
                                                <td class="text-center">{{ $row['available'] }}</td>
                                                <td class="text-center">
                                                    @if($row['is_admin'])
                                                        <span class="text-muted">{{ __('Always (Admin)') }}</span>
                                                    @else
                                                        <input type="checkbox" name="allowed_sharers[]" value="{{ $row['id'] }}"
                                                               {{ $row['can_share'] ? 'checked' : '' }}>
                                                    @endif
                                                </td>
                                                <td class="text-center">
                                                    <a href="{{ route('userdrive.index', ['user_id' => $row['id']]) }}" class="btn btn-xs btn-default">
                                                        {{ __('Open Drive') }}
                                                    </a>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <button type="submit" class="btn btn-primary btn-sm">
                                {{ __('Save Storage & Sharing Settings') }}
                            </button>
                        </div>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
