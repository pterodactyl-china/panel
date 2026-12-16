<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Unit\Services\Extensions\ExtensionDistFilesTest;

use Illuminate\Support\Facades\File;
use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Pterodactyl\Services\Extensions\ExtensionAssetPublisher;
use Pterodactyl\Services\Extensions\ExtensionDistFiles;
use Pterodactyl\Services\Extensions\ExtensionManifestValidator;
use Pterodactyl\Services\Extensions\ExtensionStylesheetInspector;
use Pterodactyl\Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ptero-dist-'.uniqid();
    File::ensureDirectoryExists($this->directory.'/dist');
    File::put($this->directory.'/extension.json', json_encode(['id' => 'probe', 'name' => 'Probe', 'version' => '1.0.0', 'ui' => ['entry' => 'dist/client.js']], JSON_THROW_ON_ERROR));
    File::put($this->directory.'/dist/client.js', 'export default {};');
});

afterEach(fn () => File::deleteDirectory($this->directory));

function put(string $root, string $relative, string $contents = ''): void
{
    File::ensureDirectoryExists(dirname($root.'/'.$relative));
    File::put($root.'/'.$relative, $contents);
}

it('lists every build file, including folders Finder would skip', function () {
    put($this->directory, 'dist/chunks/lazy.js');
    put($this->directory, 'dist/CVS/legacy.css');

    expect(array_keys(ExtensionDistFiles::list($this->directory.'/dist')))->toBe(['CVS/legacy.css', 'chunks/lazy.js', 'client.js']);
});

it('rejects anything that is not a static browser asset', function (string $file, string $reported, string $problem) {
    put($this->directory, 'dist/'.$file, '<?php echo 1;');

    expect(fn () => ExtensionDistFiles::list($this->directory.'/dist'))->toThrow(InvalidExtensionException::class, "dist/{$reported} 是{$problem}");
})->with([
    'php in a VCS-named folder' => ['CVS/x.php', 'CVS/x.php', '非浏览器静态资源'],
    'php in a dot folder' => ['.git/y.php', '.git', '隐藏文件'],
    'apache override' => ['.htaccess', '.htaccess', '隐藏文件'],
    'php-fpm override' => ['assets/.user.ini', 'assets/.user.ini', '隐藏文件'],
    'upper-case php' => ['assets/X.PHP', 'assets/X.PHP', '非浏览器静态资源'],
    'phtml' => ['x.phtml', 'x.phtml', '非浏览器静态资源'],
    'html document' => ['index.html', 'index.html', '非浏览器静态资源'],
]);

it('rejects symbolic links', function () {
    symlink($this->directory.'/extension.json', $this->directory.'/dist/manifest.json');

    expect(fn () => ExtensionDistFiles::list($this->directory.'/dist'))->toThrow(InvalidExtensionException::class, 'dist/manifest.json 是符号链接');
});

it('rejects a linked directory, naming it as the caller does', function () {
    File::ensureDirectoryExists($this->directory.'/theme');
    symlink($this->directory.'/dist', $this->directory.'/theme/assets');

    expect(fn () => ExtensionDistFiles::list($this->directory.'/theme/assets', 'assets'))->toThrow(InvalidExtensionException::class, 'assets 是符号链接；assets 只能包含浏览器静态资源。')
        ->and(fn () => ExtensionDistFiles::list($this->directory.'/theme/assets/', 'assets'))->toThrow(InvalidExtensionException::class, 'assets 是符号链接');
});

it('refuses to publish a build with a server-side file and publishes exactly the checked files', function () {
    $publisher = new ExtensionAssetPublisher(new ExtensionStylesheetInspector);
    config()->set('extensions.assets_directory', $this->directory.'/public');

    put($this->directory, 'dist/CVS/x.php', '<?php echo 1;');
    $manifest = (new ExtensionManifestValidator)->fromDirectory($this->directory);
    expect($publisher->unusableBuildReason($manifest))->toBe('扩展 "probe" 的 dist/CVS/x.php 是非浏览器静态资源；dist 只能包含浏览器静态资源。')
        ->and(fn () => $publisher->stage($manifest))->toThrow(InvalidExtensionException::class)
        ->and($this->directory.'/public')->not->toBeDirectory();

    File::delete($this->directory.'/dist/CVS/x.php');
    put($this->directory, 'dist/CVS/legacy.css', 'a{}');
    $version = $publisher->stage($manifest);

    expect(array_keys(ExtensionDistFiles::list($this->directory.'/public/probe/'.$version)))->toBe(['CVS/legacy.css', 'client.js']);
});
