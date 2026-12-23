<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\ConfigItemReader;

beforeEach(function () {
    $this->configPath = sys_get_temp_dir().'/etruscan-config-'.uniqid();
    $this->originalConfigPath = app()->configPath();
    File::ensureDirectoryExists($this->configPath);
    app()->useConfigPath($this->configPath);

    File::put($this->configPath.'/billing.php', "<?php\n\nreturn [\n    'trial' => ['days' => 14],\n    'tiers' => [0 => 'free', 1 => 'pro'],\n];\n");
});

afterEach(function () {
    app()->useConfigPath($this->originalConfigPath);
    File::deleteDirectory($this->configPath);
});

test('a config reference resolves to a key, a list index or the whole file', function () {
    $days = ConfigItemReader::item('config:billing.trial.days');

    expect($days)->toMatchArray(['id' => 'config:billing.trial.days', 'source' => $this->configPath.'/billing.php'])
        ->and($days['surface'] ?? null)->toBe($days['body'] ?? null)
        ->and(ConfigItemReader::item('config:billing.tiers.1'))->not->toBeNull()
        ->and(ConfigItemReader::item('CONFIG:billing'))->not->toBeNull()
        ->and(ConfigItemReader::item('config:billing')['body'] ?? null)->not->toBe($days['body'] ?? null);
});

test('a reference that names no file, no key or no config resolves to nothing', function (string $reference) {
    expect(ConfigItemReader::item($reference))->toBeNull();
})->with([
    'not a config reference' => 'billing.trial.days',
    'missing file' => 'config:missing.key',
    'missing key' => 'config:billing.trial.weeks',
    'key below a scalar' => 'config:billing.trial.days.more',
    'path traversal' => 'config:../billing',
    'empty segment' => 'config:billing..days',
]);

test('a config file that does not parse resolves to nothing', function () {
    File::put($this->configPath.'/broken.php', '<?php return [');

    expect(ConfigItemReader::item('config:broken'))->toBeNull();
});
