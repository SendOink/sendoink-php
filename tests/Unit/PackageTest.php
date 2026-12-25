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

        // GitHub's page of a version is made from what is said here, once its tag is out and can no longer move.
        self::assertNotContains('', array_map(trim(...), (array) preg_split('/^## .+$/m', self::read('CHANGELOG.md'))));
    }

    public function test_it_needs_php_and_two_of_its_extensions_alone(): void
    {
        self::assertSame(['php' => '^8.2', 'ext-curl' => '*', 'ext-json' => '*'], self::manifest()['require']);
        self::assertStringContainsString(' Requires PHP 8.2 or later with cURL. There are no other dependencies. ', self::prose());
    }

    public function test_the_versions_the_readme_names_are_those_every_change_is_tested_on(): void
    {
        self::assertSame(1, preg_match("/^ +php: \['(.+)'\]$/m", self::read('.github/workflows/test.yml'), $matrix));
        $versions = explode("', '", $matrix[1]);
        // The oldest one it installs on is one of them.
        self::assertSame("^{$versions[0]}", self::manifest()['require']['php']);

        $last = array_pop($versions);
        self::assertStringContainsString(' Every change is tested on PHP '.implode(', ', $versions)." and {$last}. ", self::prose());
    }

    public function test_the_commands_of_the_readme_are_there(): void
    {
        $manifest = self::manifest();

        self::assertStringContainsString("\n```sh\ncomposer require {$manifest['name']}\n```\n", self::read('README.md'));

        preg_match_all('/`composer ([^`]+)`/', self::read('README.md'), $commands);
        self::assertGreaterThan(2, count($commands[1]));
        self::assertSame([], array_diff($commands[1], ['install', ...array_keys($manifest['scripts'])]));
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

    public function test_an_editor_says_what_every_method_of_the_api_does(): void
    {
        $said = [];

        foreach (glob(dirname(__DIR__, 2).'/src/Resources/*.php') ?: [] as $file) {
            $class = new \ReflectionClass('SendOink\\Resources\\'.basename($file, '.php'));
            $methods = array_filter($class->getMethods(\ReflectionMethod::IS_PUBLIC), static fn (\ReflectionMethod $method): bool => ! $method->isConstructor());

            foreach ([$class, ...$methods] as $one) {
                $said["{$class->getShortName()} {$one->getName()}"] = (string) $one->getDocComment();
            }
        }

        self::assertGreaterThan(50, count($said));
        // A sentence comes first, before the types.
        self::assertSame([], array_keys(preg_grep('~\A/\*\*\s+\* [A-Z]~', $said, PREG_GREP_INVERT)));
        // And what the API gives back is a response, as in the README.
        self::assertSame([], array_keys(preg_grep('/\banswer/i', $said)));
    }

    public function test_every_action_is_githubs_own_and_held_to_a_commit(): void
    {
        $workflows = glob(dirname(__DIR__, 2).'/.github/workflows/*') ?: [];
        self::assertSame(['release.yml', 'test.yml'], array_map(basename(...), $workflows));

        foreach ($workflows as $workflow) {
            $lines = (string) file_get_contents($workflow);
            preg_match_all('/uses: (.*)/', $lines, $actions);
            self::assertNotEmpty($actions[1]);

            foreach ($actions[1] as $action) {
                self::assertMatchesRegularExpression('~\Aactions/[a-z-]+@[0-9a-f]{40} # v\d+\.\d+\.\d+\z~', $action);
            }

            self::assertStringNotContainsString('secrets.', $lines);
            self::assertStringNotContainsString('pull_request_target', $lines);
        }

        $test = self::read('.github/workflows/test.yml');
        self::assertStringContainsString("\npermissions:\n  contents: read\n\n", $test);
        self::assertSame(1, substr_count($test, 'permissions:'));
    }

    public function test_the_page_of_a_version_is_made_by_a_job_that_only_makes_pages(): void
    {
        $workflow = self::read('.github/workflows/release.yml');
        preg_match_all('/^ +[a-z-]+: (?:read|write)(?:-all)?$/m', $workflow, $permissions);
        preg_match_all('/run: .*/', $workflow, $commands);

        self::assertStringContainsString("\npermissions: {}\n", $workflow);
        self::assertSame(['      contents: write'], $permissions[0]);
        self::assertSame(['run: sh .github/release.sh'], $commands[0]);
        // Neither a request from outside starts it, nor is there anything in it that a request could take.
        self::assertDoesNotMatchRegularExpression('/pull_request|id-token|environment:|secrets\./', $workflow);
        self::assertStringContainsString('gh release create "$tag" --verify-tag ', self::read('.github/release.sh'));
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
     * The README with each sentence in one line.
     */
    private static function prose(): string
    {
        return (string) preg_replace('/\s+/', ' ', self::read('README.md'));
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
