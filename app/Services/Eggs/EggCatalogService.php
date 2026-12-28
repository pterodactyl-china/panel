<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Eggs;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Data\EggCatalogEntry;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EggCatalogService
{
    public const string INDEX_URL = 'https://eggs.pterodactyl.top/api/eggs.json';

    /** Allowed GitHub mirror bases for downloading catalog egg definitions. */
    public const array GITHUB_MIRRORS = [
        'ghfast.top' => 'https://ghfast.top',
        'ghproxy.net' => 'https://ghproxy.net',
        'gh-proxy.com' => 'https://gh-proxy.com',
        'github.chenc.dev' => 'https://github.chenc.dev',
        'fastgit.cc' => 'https://fastgit.cc',
        'gh.noki.icu' => 'https://gh.noki.icu',
        'cors.isteed.cc' => 'https://cors.isteed.cc',
        'gh-proxy.org' => 'https://gh-proxy.org',
        'githubproxy.gohj99.site' => 'https://githubproxy.gohj99.site',
        'github.xxlab.tech' => 'https://github.xxlab.tech',
    ];

    private const string CACHE_KEY = 'egg_catalog:pterodactyl-china:v1';

    /** @return list<string> */
    public static function mirrorChoices(): array
    {
        return ['auto', 'direct', ...array_keys(self::GITHUB_MIRRORS)];
    }

    /** @return list<EggCatalogEntry> */
    public function all(): array
    {
        $contents = Cache::remember(self::CACHE_KEY, 3600, function (): string {
            $contents = $this->downloadUrl(self::INDEX_URL);
            EggCatalogEntry::listFromJson($contents);

            return $contents;
        });

        return EggCatalogEntry::listFromJson($contents);
    }

    public function refresh(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function download(EggCatalogEntry $entry, string $mirror = 'direct'): string
    {
        $url = $entry->downloadUrl();

        $isAuto = $mirror === 'auto';
        foreach ($this->candidateUrls($url, $mirror) as $candidate) {
            $body = $this->tryDownload($candidate, $url, $isAuto && $candidate !== $url);
            if ($body !== null) {
                return $body;
            }
        }

        throw new HttpException(502, '无法从 Pterodactyl 预设目录下载，请切换下载源后重试。');
    }

    /** @return list<string> */
    private function candidateUrls(string $url, string $mirror): array
    {
        if ($mirror === 'auto') {
            return [
                ...array_map(static fn (string $base): string => mb_rtrim($base, '/').'/'.$url, array_values(self::GITHUB_MIRRORS)),
                $url,
            ];
        }

        $base = self::GITHUB_MIRRORS[$mirror] ?? null;

        return $base === null ? [$url] : [mb_rtrim($base, '/').'/'.$url];
    }

    private function tryDownload(string $url, string $originalUrl, bool $isProbe = false): ?string
    {
        try {
            $request = Http::acceptJson()->withoutRedirecting()
                ->connectTimeout($isProbe ? 1 : 3)
                ->timeout($isProbe ? 3 : 10);

            $response = $request->get($url);
        } catch (ConnectionException) {
            return null;
        }

        // Some proxies redirect back to the validated raw.githubusercontent.com URL.
        if ($url !== $originalUrl && $response->redirect() && $response->header('Location') === $originalUrl) {
            return $this->tryDownload($originalUrl, $originalUrl);
        }

        return $response->successful() ? $response->body() : null;
    }

    private function downloadUrl(string $url): string
    {
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(10)->withoutRedirecting()->get($url);
        } catch (ConnectionException $connectionException) {
            throw new HttpException(502, '无法连接 Pterodactyl 预设目录，请重试。', $connectionException);
        }

        throw_unless($response->successful(), HttpException::class, 502, '无法从 Pterodactyl 预设目录下载，请重试。');

        return $response->body();
    }
}
