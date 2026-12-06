<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * New versions of the cashier app. The owner uploads the built files, with the names the build gives
 * them, to storage/app/private/app-updates on the server; the app asks for the newest one for its
 * platform and installs it over itself, keeping its data.
 */
class AppUpdateController extends Controller
{
    public const DIRECTORY = 'app-updates';

    private const PATTERNS = [
        'windows' => '/^WaslaPOS-windows-(\d+\.\d+\.\d+)-build(\d+)\.zip$/',
        'android' => '/^WaslaPOS-(\d+\.\d+\.\d+)-build(\d+)\.apk$/',
    ];

    public function latest(Request $request): JsonResponse
    {
        $latest = $this->newest($this->platform($request));
        if ($latest === null) {
            return response()->json(['latest' => null]);
        }
        $disk = Storage::disk('local');
        $size = $disk->size($latest['path']);
        $sha256 = Cache::remember(
            'app-update:'.$latest['file'].':'.$size.':'.$disk->lastModified($latest['path']),
            now()->addDays(30),
            fn (): string => hash_file('sha256', $disk->path($latest['path'])),
        );

        return response()->json(['latest' => [
            'platform' => $latest['platform'],
            'version' => $latest['version'],
            'build' => $latest['build'],
            'file' => $latest['file'],
            'size' => $size,
            'sha256' => $sha256,
        ]]);
    }

    public function download(Request $request): StreamedResponse
    {
        $latest = $this->newest($this->platform($request));
        abort_if($latest === null, 404);

        return Storage::disk('local')->download($latest['path'], $latest['file'], [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    private function platform(Request $request): string
    {
        return $request->validate([
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PATTERNS))],
        ])['platform'];
    }

    /** @return array{platform: string, version: string, build: int, file: string, path: string}|null */
    private function newest(string $platform): ?array
    {
        $newest = null;
        foreach (Storage::disk('local')->files(self::DIRECTORY) as $path) {
            $file = basename($path);
            if (! preg_match(self::PATTERNS[$platform], $file, $match)) {
                continue;
            }
            $build = (int) $match[2];
            if ($newest === null || $build > $newest['build']) {
                $newest = ['platform' => $platform, 'version' => $match[1], 'build' => $build, 'file' => $file, 'path' => $path];
            }
        }

        return $newest;
    }
}
