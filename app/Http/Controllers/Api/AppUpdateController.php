<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * New versions of the cashier app. Its Release workflow builds the Windows zip and Android APK and
 * publishes them as a GitHub release; the app asks here for the newest one for its platform and
 * downloads it through this server, so nobody uploads files by hand.
 */
class AppUpdateController extends Controller
{
    private const PATTERNS = [
        'windows' => '/^WaslaPOS-windows-(\d+\.\d+\.\d+)-build(\d+)\.zip$/',
        'android' => '/^WaslaPOS-(\d+\.\d+\.\d+)-build(\d+)\.apk$/',
    ];

    public function latest(Request $request): JsonResponse
    {
        $latest = $this->newest($this->platform($request));

        return response()->json(['latest' => $latest === null ? null : [
            'platform' => $latest['platform'],
            'version' => $latest['version'],
            'build' => $latest['build'],
            'file' => $latest['file'],
            'size' => $latest['size'],
            'sha256' => $latest['sha256'],
        ]]);
    }

    public function download(Request $request): StreamedResponse
    {
        $latest = $this->newest($this->platform($request));
        abort_if($latest === null, 404);
        $body = Http::withOptions(['stream' => true])->timeout(600)
            ->get($latest['url'])->throw()->toPsrResponse()->getBody();

        return response()->stream(function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(262144);
                flush();
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $latest['size'],
            'Content-Disposition' => 'attachment; filename="'.$latest['file'].'"',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function platform(Request $request): string
    {
        return $request->validate([
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PATTERNS))],
        ])['platform'];
    }

    /** @return array{platform: string, version: string, build: int, file: string, size: int, sha256: string, url: string}|null */
    private function newest(string $platform): ?array
    {
        foreach ($this->release() as $asset) {
            if (preg_match(self::PATTERNS[$platform], $asset['file'], $match)) {
                return ['platform' => $platform, 'version' => $match[1], 'build' => (int) $match[2]] + $asset;
            }
        }

        return null;
    }

    /**
     * The newest release's app files with their checksums, asked of GitHub at most every ten minutes.
     *
     * @return list<array{file: string, size: int, sha256: string, url: string}>
     */
    private function release(): array
    {
        $key = 'app-update:release:'.config('services.app_updates.repository');
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $response = $this->github()->get('https://api.github.com/repos/'.config('services.app_updates.repository').'/releases/latest');
        if ($response->status() === 404) {
            return [];
        }
        abort_unless($response->successful(), 503, 'تعذر الوصول إلى خادم التحديثات.');

        $assets = collect($response->json('assets', []));
        $sums = [];
        $list = $assets->firstWhere('name', 'SHA256SUMS.txt');
        if ($list !== null) {
            foreach (preg_split('/\R/', (string) $this->github()->get($list['browser_download_url'])->body()) as $line) {
                if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($line), $match)) {
                    $sums[$match[2]] = strtolower($match[1]);
                }
            }
        }
        $files = $assets->map(function (array $asset) use ($sums): ?array {
            $digest = is_string($asset['digest'] ?? null) && str_starts_with($asset['digest'], 'sha256:')
                ? substr($asset['digest'], 7) : null;
            $sha256 = $sums[$asset['name']] ?? $digest;

            return $sha256 === null ? null : [
                'file' => $asset['name'],
                'size' => (int) $asset['size'],
                'sha256' => strtolower($sha256),
                'url' => $asset['browser_download_url'],
            ];
        })->filter()->values()->all();
        Cache::put($key, $files, now()->addMinutes(10));

        return $files;
    }

    private function github(): PendingRequest
    {
        $request = Http::timeout(20)->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'WaslaPOS-server']);
        $token = config('services.app_updates.token');

        return $token ? $request->withToken($token) : $request;
    }
}
