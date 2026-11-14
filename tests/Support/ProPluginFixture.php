<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Writes a small plugin with a Pro side (premium paths, __premium_only code, SDK bootstrap, a path-repository SDK
 * and one other runtime package) into a directory. Everything is created at runtime so the tests need no network.
 */
final class ProPluginFixture
{
    public const SLUG = 'mmwp-pro-fixture';

    public const CONFIG = [
        'forbid' => ['mmwp_pro_enabled', '/revenue/i'],
        'allow' => ['/revenue/i' => ['src/Database.php']],
        'freemius' => ['constants' => ['id' => 'MMWP_PF_FS_ID', 'public_key' => 'MMWP_PF_FS_PUBLIC_KEY'], 'config_file' => 'pf-freemius.php'],
        'sdk' => ['replacement' => 'Mmwp\\ProFixture\\Uninstaller::register(__FILE__, null);', 'delete' => ['src/Licensing/Freemius.php']],
    ];

    /**
     * Create the plugin tree and its composer.lock.
     *
     * @param string $dir Target directory (must exist).
     * @return void
     */
    public static function create(string $dir): void
    {
        foreach (self::files() as $path => $contents) {
            @mkdir(dirname($dir . '/' . $path), 0777, true);
            file_put_contents($dir . '/' . $path, $contents);
        }
        file_put_contents($dir . '/mmwp-free.json', (string) json_encode(self::CONFIG));
        $lock = new Process(['composer', 'update', '--no-interaction', '--no-progress', '--no-install', '--no-scripts'], $dir);
        $lock->mustRun();
    }

    /**
     * Whether the tools the fixture needs are installed.
     *
     * @return bool
     */
    public static function toolsAvailable(): bool
    {
        foreach (['rsync', 'zip', 'unzip', 'composer'] as $tool) {
            if ((new \Symfony\Component\Process\ExecutableFinder())->find($tool) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Fixture files by relative path.
     *
     * @return array<string, string>
     */
    private static function files(): array
    {
        $header = " * Plugin Name:       MMWP Pro Fixture\n * Version:           2.0.0\n * Requires at least: 6.0\n * Requires PHP:      7.4\n"
            . " * License:           GPL-2.0-or-later\n * Text Domain:       mmwp-pro-fixture\n"
            . " * @fs_premium_only /src/Pro/, /src/pro-only.php\n";
        return [
            self::SLUG . '.php' => "<?php\n/**\n{$header} */\ndefined('ABSPATH') || exit;\nrequire_once __DIR__ . '/vendor/autoload.php';\n\n"
                . "// @mmwp-sdk-begin\nrequire_once __DIR__ . '/src/Licensing/Freemius.php';\nMmwp\\ProFixture\\Licensing\\Freemius::init();\n// @mmwp-sdk-end\n\n"
                . "add_action('init', 'mmwp_pro_fixture_boot');\n",
            'readme.txt' => "=== MMWP Pro Fixture ===\nStable tag: 2.0.0\nTested up to: 6.8\nRequires PHP: 7.4\nLicense: GPLv2 or later\n\n"
                . "Free text.\n<fs_premium_only>\nPro-only text.\n</fs_premium_only>\n<fs_free_only>Free-only text.</fs_free_only>\n",
            'src/Pro/Module.php' => "<?php\nclass ProModule {}\n",
            'src/pro-only.php' => "<?php\n// pro\n",
            'src/helpers__premium_only.php' => "<?php\nfunction helper__premium_only() {}\n",
            'src/Licensing/Freemius.php' => "<?php\nclass Freemius { public static function init() { fs_dynamic_init([]); } }\n",
            'src/Database.php' => "<?php\n// revenue column kept for the upgrade path\nclass Database {}\n",
            'src/Core.php' => "<?php\nclass Core {\n    /**\n     * Pro.\n     */\n    public function advanced__premium_only() { return 1; }\n\n"
                . "    public function run() {\n        if ( \$this->is_pro__premium_only() ) {\n            echo 'pro';\n        }\n        return 'free';\n    }\n}\n",
            '.distignore' => "/.git\n/dist\n/*.zip\n/libs\n/tests\n/mmwp-free.json\n",
            'composer.json' => (string) json_encode([
                'name' => 'x/pro-fixture',
                'require' => ['freemius/wordpress-sdk' => '*', 'acme/lib' => '*'],
                'repositories' => [
                    ['type' => 'path', 'url' => 'libs/sdk', 'options' => ['symlink' => false]],
                    ['type' => 'path', 'url' => 'libs/lib', 'options' => ['symlink' => false]],
                ],
                'minimum-stability' => 'dev',
                'autoload' => ['classmap' => ['src']],
            ]),
            'libs/sdk/composer.json' => '{"name":"freemius/wordpress-sdk","version":"2.0.0","autoload":{"files":["start.php"]}}',
            'libs/sdk/start.php' => "<?php\n// freemius sdk\n",
            'libs/lib/composer.json' => '{"name":"acme/lib","version":"1.0.0","autoload":{"classmap":["."]}}',
            'libs/lib/Lib.php' => "<?php\nclass Lib {}\n",
        ];
    }
}
