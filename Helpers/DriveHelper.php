<?php

namespace Modules\UserDrive\Helpers;

use App\User;

class DriveHelper
{
    public static function getSettingsPath(): string
    {
        return storage_path('app/userdrive_settings.json');
    }

    public static function getSharesPath(): string
    {
        return storage_path('app/userdrive_shares.json');
    }

    public static function getSettings(): array
    {
        $path = self::getSettingsPath();
        $defaults = [
            // =========================================================================
            // MOUNTED HDD STORAGE LOCATION:
            // Change '/mnt/FLPStorage/freescout_drive' to your mounted HDD path (check `df -h`)
            // =========================================================================
            'storage_path'    => '/mnt/FLPStorage/freescout_drive',
            'reserve_gb'      => 5,       // Keeps 5 GB free on the HDD so the server never fills up
            'quota_mode'      => 'equal', // 'equal' (split free HDD space) or 'shared' (first-come)
            'max_file_mb'     => 50,      // Max single file upload size in MB
            'allowed_sharers' => [],      // Array of non-admin User IDs allowed to share files
        ];
        if (!file_exists($path)) {
            return $defaults;
        }
        $saved = json_decode(file_get_contents($path), true);
        return is_array($saved) ? array_merge($defaults, $saved) : $defaults;
    }

    public static function saveSettings(array $settings): void
    {
        file_put_contents(self::getSettingsPath(), json_encode($settings, JSON_PRETTY_PRINT));
    }

    /**
     * Resolves the active storage directory on the mounted HDD.
     * Falls back to FreeScout's local storage/app/user_drive if the HDD path is not mounted/writable.
     */
    public static function getBasePath(): string
    {
        $settings = self::getSettings();
        $configured = rtrim(trim((string) ($settings['storage_path'] ?? '')), '/');

        if ($configured !== '') {
            if (!is_dir($configured)) {
                @mkdir($configured, 0775, true);
            }
            if (is_dir($configured) && is_writable($configured)) {
                return $configured;
            }
        }

        $fallback = storage_path('app/user_drive');
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0775, true);
        }
        return $fallback;
    }

    public static function getUserRootPath(int $userId): string
    {
        $path = self::getBasePath() . '/user_' . $userId;
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        return $path;
    }

    public static function sanitizeFolder(string $folder): string
    {
        $folder = str_replace('\\', '/', trim($folder));
        $segments = array_filter(explode('/', $folder), function ($seg) {
            return $seg !== '' && $seg !== '.' && $seg !== '..';
        });

        $clean = [];
        foreach ($segments as $seg) {
            $safe = preg_replace('/[^A-Za-z0-9._ -]/', '_', trim($seg));
            $safe = trim($safe, '. ');
            if ($safe !== '') {
                $clean[] = $safe;
            }
        }
        return implode('/', $clean);
    }

    public static function resolveUserFolder(int $userId, string $folder): ?string
    {
        $root = realpath(self::getUserRootPath($userId));
        if (!$root) {
            return null;
        }
        $cleanFolder = self::sanitizeFolder($folder);
        if ($cleanFolder === '') {
            return $root;
        }
        $candidate = $root . DIRECTORY_SEPARATOR . $cleanFolder;
        if (!is_dir($candidate)) {
            return null;
        }
        $real = realpath($candidate);
        if (!$real || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $real;
    }

    public static function canUserShare(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        $settings = self::getSettings();
        $allowed = array_map('intval', $settings['allowed_sharers'] ?? []);
        return in_array((int) $user->id, $allowed, true);
    }

    public static function getDirectorySize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $size = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile()) {
                $size += (int) $fileInfo->getSize();
            }
        }
        return $size;
    }

    public static function getQuotaSummary(int $userId): array
    {
        $base = self::getBasePath();
        $settings = self::getSettings();

        // Measures live free space directly from the mounted HDD partition
        $diskTotal = (int) (@disk_total_space($base) ?: 0);
        $diskFree = (int) (@disk_free_space($base) ?: 0);
        $reserveBytes = max(0, (float) $settings['reserve_gb']) * 1073741824;
        $usableFree = (int) max(0, $diskFree - $reserveBytes);

        $activeUserIds = User::where('status', 1)->pluck('id')->map('intval')->all();
        if (!in_array($userId, $activeUserIds, true)) {
            $activeUserIds[] = $userId;
        }
        $userCount = max(1, count($activeUserIds));

        $totalDriveUsed = 0;
        $userUsed = 0;
        foreach ($activeUserIds as $uid) {
            $uSize = self::getDirectorySize(self::getUserRootPath($uid));
            $totalDriveUsed += $uSize;
            if ($uid === $userId) {
                $userUsed = $uSize;
            }
        }

        if (($settings['quota_mode'] ?? 'equal') === 'shared') {
            $userLimit = $userUsed + $usableFree;
            $userAvailable = $usableFree;
        } else {
            $fairShare = (int) floor(($totalDriveUsed + $usableFree) / $userCount);
            $userLimit = max($userUsed, $fairShare);
            $userAvailable = (int) max(0, min($usableFree, $fairShare - $userUsed));
        }

        return [
            'active_base_path' => $base,
            'disk_total'       => $diskTotal,
            'disk_free'        => $diskFree,
            'reserve_bytes'    => (int) $reserveBytes,
            'usable_free'      => $usableFree,
            'total_drive_used' => $totalDriveUsed,
            'user_count'       => $userCount,
            'user_used'        => $userUsed,
            'user_limit'       => $userLimit,
            'user_available'   => $userAvailable,
            'settings'         => $settings,
        ];
    }

    public static function listFolderContents(int $userId, string $folder): array
    {
        $cleanFolder = self::sanitizeFolder($folder);
        $dir = self::resolveUserFolder($userId, $cleanFolder);
        $folders = [];
        $files = [];

        if (!$dir || !is_dir($dir)) {
            return compact('folders', 'files');
        }

        $items = @scandir($dir);
        if (!is_array($items)) {
            return compact('folders', 'files');
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            $relPath = $cleanFolder !== '' ? $cleanFolder . '/' . $item : $item;
            if (is_dir($full)) {
                $folders[] = [
                    'name'     => $item,
                    'rel_path' => $relPath,
                    'modified' => (int) @filemtime($full),
                ];
            } elseif (is_file($full)) {
                $files[] = [
                    'name'     => $item,
                    'rel_path' => $relPath,
                    'size'     => (int) @filesize($full),
                    'modified' => (int) @filemtime($full),
                ];
            }
        }

        usort($folders, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        usort($files, function ($a, $b) {
            return $b['modified'] <=> $a['modified'];
        });

        return compact('folders', 'files');
    }

    public static function getShares(): array
    {
        $path = self::getSharesPath();
        if (!file_exists($path)) {
            return [];
        }
        $data = json_decode(file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    public static function saveShares(array $shares): void
    {
        file_put_contents(self::getSharesPath(), json_encode(array_values($shares), JSON_PRETTY_PRINT));
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, 2) . ' ' . $unit;
            }
            $value /= 1024;
        }
        return number_format($value, 2) . ' TB';
    }
}
