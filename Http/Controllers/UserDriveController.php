<?php

namespace Modules\UserDrive\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\User;
use Modules\UserDrive\Helpers\DriveHelper;

class UserDriveController extends Controller
{
    private function resolveTargetUserId(Request $request): int
    {
        $current = auth()->user();
        if ($current->isAdmin() && $request->filled('user_id')) {
            $requested = (int) $request->input('user_id');
            if ($requested > 0 && User::where('id', $requested)->exists()) {
                return $requested;
            }
        }
        return (int) $current->id;
    }

    public function index(Request $request)
    {
        $currentUser = auth()->user();
        $isAdmin = $currentUser->isAdmin();
        $targetUserId = $this->resolveTargetUserId($request);
        $targetUser = User::findOrFail($targetUserId);
        $currentFolder = DriveHelper::sanitizeFolder((string) $request->query('folder', ''));

        if (!DriveHelper::resolveUserFolder($targetUserId, $currentFolder)) {
            $currentFolder = '';
        }

        $summary = DriveHelper::getQuotaSummary($targetUserId);
        $contents = DriveHelper::listFolderContents($targetUserId, $currentFolder);
        $folders = $contents['folders'];
        $files = $contents['files'];

        $canShare = DriveHelper::canUserShare($currentUser);
        $allUsers = User::where('status', 1)->orderBy('first_name')->get();
        $userNames = [];
        foreach ($allUsers as $u) {
            $userNames[(int) $u->id] = $u->getFullName() . ($u->isAdmin() ? ' [Admin]' : '');
        }

        $allShares = DriveHelper::getShares();
        $fileShares = [];
        $sharedWithMe = [];

        foreach ($allShares as $idx => $share) {
            $ownerId = (int) ($share['owner_id'] ?? 0);
            $recipientId = (int) ($share['shared_with_id'] ?? 0);
            $relPath = (string) ($share['rel_path'] ?? '');

            if ($ownerId === $targetUserId) {
                $fileShares[$relPath][] = [
                    'index'          => $idx,
                    'shared_with_id' => $recipientId,
                    'recipient_name' => $userNames[$recipientId] ?? ('User #' . $recipientId),
                ];
            }

            if ($recipientId === (int) $currentUser->id) {
                $ownerRoot = realpath(DriveHelper::getUserRootPath($ownerId));
                $full = $ownerRoot ? realpath($ownerRoot . DIRECTORY_SEPARATOR . $relPath) : false;
                if ($ownerRoot && $full && strpos($full, $ownerRoot . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
                    $sharedWithMe[] = [
                        'owner_id'   => $ownerId,
                        'owner_name' => $userNames[$ownerId] ?? ('User #' . $ownerId),
                        'rel_path'   => $relPath,
                        'file_name'  => basename($relPath),
                        'size'       => (int) @filesize($full),
                    ];
                }
            }
        }

        $allowedSharers = array_map('intval', $summary['settings']['allowed_sharers'] ?? []);
        $adminRows = [];
        if ($isAdmin) {
            foreach ($allUsers as $u) {
                $uSummary = DriveHelper::getQuotaSummary((int) $u->id);
                $adminRows[] = [
                    'id'        => (int) $u->id,
                    'name'      => $userNames[(int) $u->id],
                    'is_admin'  => $u->isAdmin(),
                    'can_share' => $u->isAdmin() || in_array((int) $u->id, $allowedSharers, true),
                    'used'      => DriveHelper::formatBytes($uSummary['user_used']),
                    'available' => DriveHelper::formatBytes($uSummary['user_available']),
                ];
            }
        }

        return view('userdrive::index', compact(
            'isAdmin',
            'targetUser',
            'currentFolder',
            'summary',
            'folders',
            'files',
            'canShare',
            'allUsers',
            'fileShares',
            'sharedWithMe',
            'adminRows'
        ));
    }

    public function createFolder(Request $request)
    {
        $targetUserId = $this->resolveTargetUserId($request);
        $parent = DriveHelper::sanitizeFolder((string) $request->input('parent_folder', ''));
        $newName = DriveHelper::sanitizeFolder((string) $request->input('folder_name', ''));
        $newName = str_replace('/', '_', $newName);

        if ($newName === '') {
            \Session::flash('flash_error_floating', __('Please enter a valid folder name.'));
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $parent]);
        }

        $parentDir = DriveHelper::resolveUserFolder($targetUserId, $parent);
        if (!$parentDir) {
            \Session::flash('flash_error_floating', __('Parent folder not found.'));
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId]);
        }

        $targetDir = $parentDir . DIRECTORY_SEPARATOR . $newName;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
            \Session::flash('flash_success_floating', __('Folder created: ') . $newName);
        } else {
            \Session::flash('flash_error_floating', __('A folder with that name already exists.'));
        }

        $nextFolder = $parent !== '' ? $parent . '/' . $newName : $newName;
        return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $nextFolder]);
    }

    public function upload(Request $request)
    {
        $targetUserId = $this->resolveTargetUserId($request);
        $folder = DriveHelper::sanitizeFolder((string) $request->input('folder', ''));
        $destDir = DriveHelper::resolveUserFolder($targetUserId, $folder);

        if (!$destDir) {
            \Session::flash('flash_error_floating', __('Target folder does not exist.'));
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId]);
        }

        if (!$request->hasFile('drive_file') || !$request->file('drive_file')->isValid()) {
            \Session::flash('flash_error_floating', __('Please choose a valid file to upload.'));
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $folder]);
        }

        $file = $request->file('drive_file');
        $fileSize = (int) $file->getSize();
        $summary = DriveHelper::getQuotaSummary($targetUserId);
        $maxFileBytes = max(1, (int) $summary['settings']['max_file_mb']) * 1048576;

        if ($fileSize > $maxFileBytes) {
            \Session::flash('flash_error_floating', __('File exceeds the per-file limit of ') . $summary['settings']['max_file_mb'] . ' MB.');
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $folder]);
        }

        if ($fileSize > $summary['user_available']) {
            \Session::flash(
                'flash_error_floating',
                __('Not enough storage remaining. Available: ') . DriveHelper::formatBytes($summary['user_available'])
            );
            return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $folder]);
        }

        $rawName = basename((string) $file->getClientOriginalName());
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $rawName);
        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
            $safeName = 'file_' . time();
        }
        if (file_exists($destDir . DIRECTORY_SEPARATOR . $safeName)) {
            $safeName = time() . '_' . $safeName;
        }

        $file->move($destDir, $safeName);

        \Session::flash('flash_success_floating', __('Uploaded: ') . $safeName);
        return redirect()->route('userdrive.index', ['user_id' => $targetUserId, 'folder' => $folder]);
    }

    public function download(Request $request)
    {
        $currentUser = auth()->user();
        $ownerId = (int) $request->query('owner_id', $currentUser->id);
        $relPath = DriveHelper::sanitizeFolder((string) $request->query('path', ''));

        $allowed = ($ownerId === (int) $currentUser->id) || $currentUser->isAdmin();
        if (!$allowed) {
            foreach (DriveHelper::getShares() as $share) {
                if ((int) ($share['owner_id'] ?? 0) === $ownerId
                    && (int) ($share['shared_with_id'] ?? 0) === (int) $currentUser->id
                    && (string) ($share['rel_path'] ?? '') === $relPath) {
                    $allowed = true;
                    break;
                }
            }
        }

        if (!$allowed || $relPath === '') {
            abort(403);
        }

        $root = realpath(DriveHelper::getUserRootPath($ownerId));
        $fullPath = $root ? realpath($root . DIRECTORY_SEPARATOR . $relPath) : false;

        if (!$root || !$fullPath || strpos($fullPath, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
            abort(404);
        }

        return response()->download($fullPath, basename($fullPath), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function share(Request $request)
    {
        $currentUser = auth()->user();
        if (!DriveHelper::canUserShare($currentUser)) {
            abort(403, __('You do not have permission to share files.'));
        }

        $ownerId = $this->resolveTargetUserId($request);
        $relPath = DriveHelper::sanitizeFolder((string) $request->input('rel_path', ''));
        $folder = DriveHelper::sanitizeFolder((string) $request->input('folder', ''));
        $recipientId = (int) $request->input('shared_with_id', 0);

        if ($recipientId <= 0 || $recipientId === $ownerId || $relPath === '') {
            \Session::flash('flash_error_floating', __('Select another user or admin to share with.'));
return redirect()->route('userdrive.index', ['user_id' => $ownerId, 'folder' => $folder]);
}
$shares = DriveHelper::getShares();
foreach ($shares as $s) {
if ((int) $s['owner_id'] === $ownerId && (int) $s['shared_with_id'] === $recipientId && $s['rel_path'] === $relPath) {
\Session::flash('flash_success_floating', __('Already shared with that user.'));
return redirect()->route('userdrive.index', ['user_id' => $ownerId, 'folder' => $folder]);
}
}
$shares[] = [
'owner_id'       => $ownerId,
'shared_with_id' => $recipientId,
'rel_path'       => $relPath,
];
DriveHelper::saveShares($shares);
\Session::flash('flash_success_floating', __('File shared.'));
return redirect()->route('userdrive.index', ['user_id' => $ownerId, 'folder' => $folder]);
}
public function unshare(Request $request)
{
$ownerId = $this->resolveTargetUserId($request);
$folder = DriveHelper::sanitizeFolder((string) $request->input('folder', ''));
$shareIndex = (int) $request->input('share_index', -1);
$shares = DriveHelper::getShares();
if (isset($shares[$shareIndex]) && ((int) $shares[$shareIndex]['owner_id'] === $ownerId || auth()->user()->isAdmin())) {
unset($shares[$shareIndex]);
DriveHelper::saveShares($shares);
\Session::flash('flash_success_floating', __('Share removed.'));
}
return redirect()->route('userdrive.index', ['user_id' => $ownerId, 'folder' => $folder]);
}
public function delete(Request $request)
{
$ownerId = $this->resolveTargetUserId($request);
$folder = DriveHelper::sanitizeFolder((string) $request->input('folder', ''));
$relPath = DriveHelper::sanitizeFolder((string) $request->input('rel_path', ''));
$root = realpath(DriveHelper::getUserRootPath($ownerId));
$fullPath = ($root && $relPath !== '') ? realpath($root . DIRECTORY_SEPARATOR . $relPath) : false;
if ($root && $fullPath && strpos($fullPath, $root . DIRECTORY_SEPARATOR) === 0 && is_file($fullPath)) {
@unlink($fullPath);
$shares = array_filter(DriveHelper::getShares(), function ($s) use ($ownerId, $relPath) {
return !((int) ($s['owner_id'] ?? 0) === $ownerId && (string) ($s['rel_path'] ?? '') === $relPath);
});
DriveHelper::saveShares($shares);
\Session::flash('flash_success_floating', __('Deleted: ') . basename($fullPath));
} else {
\Session::flash('flash_error_floating', __('File not found.'));
}
return redirect()->route('userdrive.index', ['user_id' => $ownerId, 'folder' => $folder]);
}
public function saveSettings(Request $request)
{
if (!auth()->user()->isAdmin()) {
abort(403);
}
$storagePath = rtrim(trim((string) $request->input('storage_path', '')), '/');
$mode = $request->input('quota_mode', 'equal') === 'shared' ? 'shared' : 'equal';
$reserveGb = max(0, (float) $request->input('reserve_gb', 5));
$maxFileMb = max(1, (int) $request->input('max_file_mb', 50));
$allowedSharers = array_values(array_unique(array_map('intval', $request->input('allowed_sharers', []))));
DriveHelper::saveSettings([
'storage_path'    => $storagePath,
'reserve_gb'      => $reserveGb,
'quota_mode'      => $mode,
'max_file_mb'     => $maxFileMb,
'allowed_sharers' => $allowedSharers,
]);
\Session::flash('flash_success_floating', __('Storage path, quota, and sharing permissions saved.'));
return redirect()->route('userdrive.index');
}
}
