<?php

declare(strict_types=1);

namespace Pterodactyl\Console\Commands;

use Closure;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pterodactyl\Services\FilesystemChanges;
use RuntimeException;
use Symfony\Component\Console\Helper\ProgressBar;

#[Description('从 GitHub 下载 Pterodactyl 新版本压缩包，并执行常规升级命令。')]
#[Signature('p:upgrade
        {--user= : 运行 PHP 的用户，所有文件将归属于该用户。}
        {--group= : 运行 PHP 的用户组，所有文件将归属于该用户组。}
        {--url= : 指定要下载的压缩包。}
        {--release= : 要从 GitHub 下载的指定 Pterodactyl 版本，留空则使用最新的 2.x 版本。}
        {--skip-download : 设置后不下载压缩包。}')]
class UpgradeCommand extends Command
{
    public const string RELEASES_URL = 'https://api.github.com/repos/pterodactyl/panel/releases';

    protected const string DEFAULT_URL = 'https://github.com/pterodactyl/panel/releases/download/v%s/panel.tar.gz';

    /**
     * The only major version this command installs. Moving between major versions takes
     * the manual upgrade guide: unpacking one over the other leaves the Panel offline.
     */
    private const int MAJOR_VERSION = 2;

    private const string UPGRADE_GUIDE_URL = 'https://docs.pterodactyl.top/v2/upgrading/upgrading-from-v1';

    /**
     * Executes an upgrade command which will run through all of our standard
     * commands for Pterodactyl and enable users to basically just download
     * the archive and execute this and be done.
     *
     * This places the application in maintenance mode as well while the commands
     * are being executed.
     *
     * @throws Exception
     */
    public function handle(FilesystemChanges $files): int
    {
        $skipDownload = $this->option('skip-download');
        $url = null;
        if (! $skipDownload) {
            $url = $this->getUrl();
            $this->output->warning('此命令不会校验下载资源的完整性，继续前请确认您信任下载来源。若不想下载压缩包，请使用 --skip-download 参数，或在下方问题中回答「否」。');
            $this->output->comment('下载来源（通过 --url= 指定）：');
            $this->line($url);
        }

        $user = is_string($this->option('user')) ? $this->option('user') : 'www-data';
        $group = is_string($this->option('group')) ? $this->option('group') : 'www-data';
        if ($this->input->isInteractive()) {
            if (! $skipDownload) {
                $skipDownload = ! $this->confirm('是否下载并解压上面显示的压缩包？', true);
            }

            if (($this->option('user')) === null) {
                $ownerId = fileowner('public');
                $userDetails = $ownerId !== false ? posix_getpwuid($ownerId) : false;
                $user = $userDetails !== false ? $userDetails['name'] : 'www-data';

                if (! $this->confirm("检测到您的 Web 服务器用户为 <fg=blue>[{$user}]:</>，是否正确？", true)) {
                    $user = $this->anticipate(
                        '请输入运行 Web 服务器进程的用户名。不同系统有所不同，常见为「www-data」「nginx」或「apache」。',
                        [
                            'www-data',
                            'nginx',
                            'apache',
                        ]
                    );
                    throw_unless(is_string($user), InvalidArgumentException::class, '必须提供运行 Web 服务器的用户。');
                }
            }

            if (($this->option('group')) === null) {
                $groupId = filegroup('public');
                $groupDetails = $groupId !== false ? posix_getgrgid($groupId) : false;
                $group = $groupDetails !== false ? $groupDetails['name'] : 'www-data';

                if (! $this->confirm("检测到您的 Web 服务器用户组为 <fg=blue>[{$group}]:</>，是否正确？", true)) {
                    $group = $this->anticipate(
                        '请输入运行 Web 服务器进程的用户组名，通常与用户名相同。',
                        [
                            'www-data',
                            'nginx',
                            'apache',
                        ]
                    );
                    throw_unless(is_string($group), InvalidArgumentException::class, '必须提供运行 Web 服务器的用户组。');
                }
            }

            if (! $this->confirm('确定要为面板执行升级流程吗？')) {
                $this->warn('升级流程已被用户终止。');

                return self::SUCCESS;
            }
        }

        $download = ! $skipDownload && $url !== null;
        $bar = $this->output->createProgressBar($download ? 11 : 9);
        $bar->start();

        $directory = null;

        try {
            // The archive is downloaded and checked before maintenance mode, so a failed
            // download or an archive from another major version leaves the Panel online.
            $archive = null;
            if ($download) {
                $directory = storage_path('app/.upgrade-'.Str::uuid());
                throw_unless(File::makeDirectory($directory, 0700, true), Exception::class, '无法创建临时升级目录。');
                $archive = $directory.DIRECTORY_SEPARATOR.'panel.tar.gz';

                $this->withProgress($bar, fn () => $this->download($url, $archive, $directory));
            }

            $this->withProgress($bar, fn () => $this->runArtisan('down'));

            if ($archive !== null) {
                $this->withProgress($bar, fn () => $this->runProcess(['tar', '-xzvf', $archive, '--directory', $this->getLaravel()->basePath()]));
            }

            $this->withProgress($bar, fn () => $this->runProcess(['chmod', '-R', '755', 'storage', 'bootstrap/cache']));

            $this->withProgress($bar, function (): void {
                $command = ['composer', 'install', '--no-ansi'];
                if ($this->getLaravel()->isProduction() && ! config('app.debug')) {
                    $command[] = '--optimize-autoloader';
                    $command[] = '--no-dev';
                }

                $this->runProcess($command);
            });

            $this->withProgress($bar, fn () => $this->runArtisan('view:clear'));
            $this->withProgress($bar, fn () => $this->runArtisan('config:clear'));
            $this->withProgress($bar, fn () => $this->runArtisan('migrate', ['--force', '--seed']));
            $this->withProgress($bar, fn () => $this->runProcess(['chown', '-R', "{$user}:{$group}", $this->getLaravel()->basePath()]));
            $this->withProgress($bar, fn () => $this->runArtisan('queue:restart'));
            $this->withProgress($bar, fn () => $this->runArtisan('up'));
        } finally {
            if ($directory !== null) {
                rescue(fn () => $files->delete($directory));
            }
        }

        $this->newLine(2);
        $this->info('面板已成功升级。请同时更新所有 Wings 实例：https://docs.pterodactyl.top/v2/wings/upgrading');

        return self::SUCCESS;
    }

    protected function withProgress(ProgressBar $bar, Closure $callback): void
    {
        $bar->clear();
        $callback();
        $bar->advance();
        $bar->display();
    }

    protected function getUrl(): string
    {
        $url = $this->option('url');
        if (is_string($url) && $url !== '') {
            return $url;
        }

        $release = $this->option('release');
        if (is_string($release) && $release !== '') {
            $release = mb_ltrim($release, 'v');
            throw_if(
                $this->majorVersion($release) === null,
                InvalidArgumentException::class,
                sprintf('--release 必须填写完整的版本号，例如 %d.0.1。', self::MAJOR_VERSION),
            );
            throw_unless(
                $this->majorVersion($release) === self::MAJOR_VERSION,
                RuntimeException::class,
                $this->otherMajorMessage(sprintf('版本 %s 不是 %d.x 版本。', $release, self::MAJOR_VERSION)),
            );

            return sprintf(self::DEFAULT_URL, $release);
        }

        return sprintf(self::DEFAULT_URL, $this->latestRelease());
    }

    /**
     * The newest published, stable release of this major version. GitHub's "latest release"
     * is not used: it can point at another major version, such as a 1.x release published
     * after 2.0.
     */
    private function latestRelease(): string
    {
        $latest = null;
        for ($page = 1; $page <= 10; $page++) {
            try {
                $releases = Http::acceptJson()
                    ->connectTimeout(5)
                    ->timeout(15)
                    ->get(self::RELEASES_URL, ['per_page' => 100, 'page' => $page])
                    ->throw()
                    ->json();
            } catch (ConnectionException|RequestException $exception) {
                // Unauthenticated GitHub API requests are rate limited per IP address, which
                // shared hosts can run into.
                throw new RuntimeException(sprintf('无法在 GitHub 查询最新的 %d.x 版本：%s 请使用 --release 指定要安装的版本。', self::MAJOR_VERSION, mb_rtrim($exception->getMessage(), '.').'.'), $exception->getCode(), previous: $exception);
            }

            if (! is_array($releases)) {
                break;
            }

            foreach ($releases as $release) {
                if (! is_array($release) || ($release['draft'] ?? true) !== false || ($release['prerelease'] ?? true) !== false) {
                    continue;
                }

                $tag = $release['tag_name'] ?? null;
                if (! is_string($tag) || preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $matches) !== 1) {
                    continue;
                }

                $version = $matches[1];
                if ($this->majorVersion($version) === self::MAJOR_VERSION && ($latest === null || version_compare($version, $latest, '>'))) {
                    $latest = $version;
                }
            }

            if (count($releases) < 100) {
                break;
            }
        }

        if ($latest === null) {
            throw new RuntimeException(sprintf('尚未发布任何 %d.x 版本。请使用 --release 或 --url 指定要安装的压缩包。', self::MAJOR_VERSION));
        }

        return $latest;
    }

    /**
     * Downloads the archive and checks, from the version it carries, that it is a release of
     * this major version. This also covers --url, where the version isn't known in advance.
     */
    private function download(string $url, string $archive, string $directory): void
    {
        $this->runProcess(['curl', '--fail', '--location', '--output', $archive, $url]);
        $this->runProcess(['tar', '-xzf', $archive, '--directory', $directory, 'config/app.php']);

        $config = $directory.'/config/app.php';
        $version = File::exists($config) && preg_match("/'version'\s*=>\s*'([^']+)'/", File::get($config), $matches) === 1 ? $matches[1] : null;

        throw_unless(
            $version !== null && $this->majorVersion($version) === self::MAJOR_VERSION,
            RuntimeException::class,
            $this->otherMajorMessage($version === null
                ? sprintf('下载的压缩包不是面板 %d.x 版本。', self::MAJOR_VERSION)
                : sprintf('下载的压缩包是面板 %s，并非 %d.x 版本。', $version, self::MAJOR_VERSION)),
        );
    }

    private function majorVersion(string $version): ?int
    {
        return preg_match('/^(\d+)\.\d+\.\d+/', $version, $matches) === 1 ? (int) $matches[1] : null;
    }

    private function otherMajorMessage(string $problem): string
    {
        return sprintf(
            '%s p:upgrade 只能安装 %d.x 版本。如需跨大版本升级，请参阅 %s',
            $problem,
            self::MAJOR_VERSION,
            self::UPGRADE_GUIDE_URL,
        );
    }

    /** @param list<string> $arguments */
    private function runArtisan(string $command, array $arguments = []): void
    {
        $this->runProcess([PHP_BINARY, 'artisan', $command, '--no-interaction', ...$arguments]);
    }

    /** @param list<string> $command */
    private function runProcess(array $command): void
    {
        $this->line('$upgrader> '.implode(' ', $command));
        Process::path($this->getLaravel()->basePath())
            ->timeout(10 * 60)
            ->run($command, fn (string $type, string $output) => $this->output->write($output))
            ->throw();
    }
}
