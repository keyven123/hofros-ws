<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Stores publicly viewable uploads (unit photos, website hero images) on the disk
 * named by UPLOADS_DISK: "public" (server's storage/app/public) or "s3" (DigitalOcean Spaces).
 */
final class PublicUploads
{
    public static function disk(): string
    {
        return (string) config('filesystems.uploads_disk', 'public');
    }

    /**
     * Stores the file under $directory and returns the URL to save: "/storage/..." on the
     * local public disk (as before), or the absolute Spaces/CDN URL on s3.
     */
    public static function store(UploadedFile $file, string $directory, ?string $name = null): string
    {
        $disk = self::disk();
        $options = ['disk' => $disk, 'visibility' => 'public'];

        $path = $name === null
            ? $file->store($directory, $options)
            : $file->storeAs($directory, $name, $options);

        if ($path === false) {
            throw new \RuntimeException('The file could not be uploaded.');
        }

        $path = str_replace('\\', '/', $path);

        if (config("filesystems.disks.{$disk}.driver") === 'local') {
            return '/storage/'.$path;
        }

        return Storage::disk($disk)->url($path);
    }
}
