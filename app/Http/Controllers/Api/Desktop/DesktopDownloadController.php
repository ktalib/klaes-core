<?php

namespace App\Http\Controllers\Api\Desktop;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\File;

/**
 * KLAES-CORE Survey Desktop downloads (user, 2026-11-20: "keep the downloadable version in our storage folder so the
 * app's updater can update from there"). The installers and latest.json live in storage/app/desktop-releases; they
 * are served at /downloads/desktop/<file>, the address built into the app's updater, so copies already installed
 * find new versions too. /downloads/desktop on its own downloads the newest installer.
 *
 * Public, as the installer is: it holds no surveyor names or keys. Only latest.json and Setup-<version>.exe are served.
 */
class DesktopDownloadController extends Controller
{
    public const FOLDER = 'app/desktop-releases';
    public const FILES = 'latest\.json|KLAES-CORE-Survey-Desktop-Setup-\d+\.\d+\.\d+\.exe';

    public static function folder(): string
    {
        return storage_path(self::FOLDER);
    }

    public function file(string $file)
    {
        $path = self::folder() . DIRECTORY_SEPARATOR . $file;
        abort_unless(preg_match('/^(' . self::FILES . ')$/', $file) && File::isFile($path), 404);

        if ($file === 'latest.json') {
            // Never cached, so a new release is seen at once.
            return response()->file($path, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, max-age=0']);
        }

        // About 200 MB: on Windows PHP's time limit is wall-clock time, so a slow link must not cut the download short.
        @set_time_limit(0);

        return response()->download($path, $file, ['Content-Type' => 'application/vnd.microsoft.portable-executable']);
    }

    /** The newest installer, as named in latest.json. */
    public function latest()
    {
        $manifest = self::folder() . DIRECTORY_SEPARATOR . 'latest.json';
        abort_unless(File::isFile($manifest), 404);
        $name = basename((string) parse_url((string) (json_decode(File::get($manifest), true)['installer']['url'] ?? ''), PHP_URL_PATH));

        return $this->file($name);
    }
}
