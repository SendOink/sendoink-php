<?php

declare(strict_types=1);

namespace SendOink\Tests\Unit;

use SendOink\SendOink;
use SendOink\Tests\TestCase;

final class PackageTest extends TestCase
{
    public function test_the_version_it_says_is_the_newest_of_the_changelog(): void
    {
        preg_match_all('/^## (.+)$/m', self::read('CHANGELOG.md'), $versions);

        self::assertSame(SendOink::VERSION, $versions[1][0]);
        self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', SendOink::VERSION);
        // Packagist takes the version from the tag, and one written here could say another.
        self::assertArrayNotHasKey('version', self::manifest());
    }

    public function test_it_needs_php_and_two_of_its_extensions_alone(): void
    {
        self::assertSame(['php' => '^8.2', 'ext-curl' => '*', 'ext-json' => '*'], self::manifest()['require']);
        self::assertStringContainsString('It needs PHP 8.2 or later with cURL', self::read('README.md'));
    }

    public function test_it_uses_no_extension_it_does_not_ask_for(): void
    {
        // What every PHP has. SPL's and the core's among them.
        $may = ['core', 'curl', 'json', 'date', 'hash', 'pcre', 'random', 'spl', 'standard', 'reflection'];

        foreach (self::sources() as $file => $code) {
            foreach (\PhpToken::tokenize($code) as $token) {
                $name = ltrim($token->text, '\\');

                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                    $of = match (true) {
                        function_exists($name) => (new \ReflectionFunction($name))->getExtensionName(),
                        class_exists($name) || interface_exists($name) => (new \ReflectionClass($name))->getExtensionName(),
                        default => false,
                    };

                    self::assertContains($of === false ? 'core' : strtolower($of), $may, "{$name} in {$file}");
                }
            }
        }
    }

    public function test_what_installs_is_the_library_and_nothing_else(): void
    {
        $root = dirname(__DIR__, 2);

        if (! file_exists("{$root}/.git")) {
            self::markTestSkipped('This is not a repository.');
        }

        // As GitHub makes the archive that Composer downloads. In a container the folder may be of another user.
        $process = proc_open(['git', '-c', 'safe.directory=*', 'archive', '--format=tar', 'HEAD'], [1 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($process);
        $tar = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process));

        $files = [];

        for ($at = 0; trim($name = rtrim(substr($tar, $at, 100), "\0")) !== ''; $at += 512 * (1 + (int) ceil(octdec(trim(substr($tar, $at + 124, 12), " \0")) / 512))) {
            // Not the folders, nor the header with the commit that comes first.
            if ($tar[$at + 156] === '0') {
                $files[] = $name;
            }
        }

        sort($files);
        $expected = ['CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json', ...array_keys(self::sources())];
        sort($expected);

        self::assertGreaterThan(20, count($files));
        self::assertSame($expected, $files);
    }

    public function test_every_file_is_strict_about_types_and_is_named_as_its_class(): void
    {
        foreach (self::sources() as $file => $code) {
            self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $code, $file);

            $name = 'SendOink\\'.str_replace('/', '\\', substr($file, strlen('src/'), -strlen('.php')));
            self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name), $name);
        }
    }

    public function test_every_action_is_githubs_own_and_held_to_a_commit(): void
    {
        $workflows = (array) glob(dirname(__DIR__, 2).'/.github/workflows/*');
        self::assertNotEmpty($workflows);

        foreach ($workflows as $workflow) {
            $lines = (string) file_get_contents((string) $workflow);
            preg_match_all('/uses: (.*)/', $lines, $actions);
            self::assertNotEmpty($actions[1]);

            foreach ($actions[1] as $action) {
                self::assertMatchesRegularExpression('~\Aactions/[a-z-]+@[0-9a-f]{40} # v\d+\.\d+\.\d+\z~', $action);
            }

            self::assertStringContainsString("\npermissions:\n  contents: read\n\n", $lines);
            self::assertStringNotContainsString('secrets.', $lines);
            self::assertSame(1, substr_count($lines, 'permissions:'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        $manifest = json_decode(self::read('composer.json'), true);
        self::assertIsArray($manifest);

        return $manifest;
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2)."/{$file}");
    }

    /**
     * @return array<string, string> What each file of the library has in it.
     */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 2);
        $sources = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/src", \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
            $sources[$name] = self::read($name);
        }

        return $sources;
    }
}
