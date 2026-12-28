<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * New versions of the cashier app. Its Release workflow builds the Windows zip and Android APK and
 * publishes them as a GitHub release; the app asks here for the newest one for its platform and
 * downloads it through this server, so nobody uploads files by hand.
 *
 * @phpstan-type AppFile array{file: string, size: int, sha256: string, url: string}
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
     * When GitHub's API refuses (its hourly limit, a bad token) or does not answer, the release is
     * read from GitHub's ordinary pages instead, which that limit does not cover; failing that, the
     * last release it gave is served, and GitHub is asked again only after a few minutes. A deploy
     * clears the cache, so right after one only the pages can stand in for the API.
     *
     * @return list<AppFile>
     */
    private function release(): array
    {
        $repository = config('services.app_updates.repository');
        $key = 'app-update:release:'.$repository;
        $lastKnownKey = 'app-update:last-known:'.$repository;
        /** @var list<AppFile>|null $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $failed = function (string $reason, array $context = []) use ($key, $lastKnownKey, $repository): array {
            Log::warning('App updates: GitHub did not give the newest release. '.$reason, ['repository' => $repository] + $context);
            $fromPages = $this->releaseFromPages($repository);
            if ($fromPages !== null) {
                Cache::put($key, $fromPages, now()->addMinutes(10));
                Cache::forever($lastKnownKey, $fromPages);

                return $fromPages;
            }
            /** @var list<AppFile>|null $lastKnown */
            $lastKnown = Cache::get($lastKnownKey);
            abort_unless(is_array($lastKnown), 503, 'تعذر الوصول إلى خادم التحديثات.');
            Cache::put($key, $lastKnown, now()->addMinutes(3));

            return $lastKnown;
        };
        try {
            $response = $this->github()->get('https://api.github.com/repos/'.$repository.'/releases/latest');
        } catch (ConnectionException $error) {
            return $failed('No answer.', ['error' => $error->getMessage()]);
        }
        if ($response->status() === 404) {
            return [];
        }
        if (! $response->successful()) {
            return $failed('GitHub answered '.$response->status().'.', [
                'status' => $response->status(),
                'message' => $response->json('message'),
                'rate_limit_remaining' => $response->header('X-RateLimit-Remaining'),
                'rate_limit_reset' => $response->header('X-RateLimit-Reset'),
                'token_configured' => filled(config('services.app_updates.token')),
            ]);
        }

        $assets = collect((array) $response->json('assets', []));
        $sums = [];
        $list = $assets->firstWhere('name', 'SHA256SUMS.txt');
        try {
            // Without the list, the checksum GitHub keeps for each file is used.
            $body = $list === null ? '' : (string) $this->github()->get($list['browser_download_url'])->body();
        } catch (ConnectionException) {
            $body = '';
        }
        if ($body !== '') {
            $sums = $this->checksums($body);
        }
        $files = array_values($assets->map(function (array $asset) use ($sums): ?array {
            $digest = is_string($asset['digest'] ?? null) && str_starts_with($asset['digest'], 'sha256:')
                ? substr($asset['digest'], 7) : null;
            $sha256 = $sums[$asset['name']] ?? $digest;

            return $sha256 === null ? null : [
                'file' => $asset['name'],
                'size' => (int) $asset['size'],
                'sha256' => strtolower($sha256),
                'url' => $asset['browser_download_url'],
            ];
        })->filter()->all());
        Cache::put($key, $files, now()->addMinutes(10));
        Cache::forever($lastKnownKey, $files);

        return $files;
    }

    /**
     * The newest release read from GitHub's pages, not its API: the latest-release page names the
     * tag, the release's SHA256SUMS.txt names its files, and each file's download gives its size.
     *
     * @return list<AppFile>|null
     */
    private function releaseFromPages(string $repository): ?array
    {
        try {
            $page = $this->githubPage()->withoutRedirecting()->get('https://github.com/'.$repository.'/releases/latest');
            if (! preg_match('#/releases/tag/([^/?\#]+)$#', (string) $page->header('Location'), $tag)) {
                return null;
            }
            $base = 'https://github.com/'.$repository.'/releases/download/'.$tag[1].'/';
            $list = $this->githubPage()->get($base.'SHA256SUMS.txt');
            if (! $list->successful()) {
                return null;
            }
            $files = [];
            foreach ($this->checksums($list->body()) as $file => $sha256) {
                $url = $base.rawurlencode($file);
                $head = $this->githubPage()->head($url);
                $size = (int) $head->header('Content-Length');
                if (! $head->successful() || $size <= 0) {
                    return null;
                }
                $files[] = ['file' => $file, 'size' => $size, 'sha256' => $sha256, 'url' => $url];
            }

            return $files === [] ? null : $files;
        } catch (ConnectionException) {
            return null;
        }
    }

    /** @return array<string, string> file name => lowercase SHA-256 */
    private function checksums(string $body): array
    {
        $sums = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($line), $match)) {
                $sums[$match[2]] = strtolower($match[1]);
            }
        }

        return $sums;
    }

    private function githubPage(): PendingRequest
    {
        return Http::timeout(20)->withHeaders(['User-Agent' => 'WaslaPOS-server']);
    }

    private function github(): PendingRequest
    {
        $request = Http::timeout(20)->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'WaslaPOS-server']);
        $token = config('services.app_updates.token');

        return $token ? $request->withToken($token) : $request;
    }
}
