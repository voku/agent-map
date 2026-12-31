<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use Generator;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Rename\MethodRenamePlan;
use voku\AgentMap\Rename\MethodRenamePlanner;

/**
 * Every program of up to three interfaces, traits and classes with one method name `m`, and PHP itself as the judge:
 * after a `safe` rename it must still load the program, and every call must reach the declaration it reached before.
 *
 * The programs have no callers, aliases, `insteadof` or magic methods.
 */
final class MethodRenameSmallProgramsTest extends TestCase
{
    private const TYPES = 3;

    private string $root = '';

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Method renames need phpstan/phpstan.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-small-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
    }

    protected function tearDown(): void
    {
        // The test was skipped.
        if ($this->root === '') {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testASafeRenameChangesNoProgramOfUpToThreeTypes(): void
    {
        $programs = [];
        for ($classes = 1; $classes <= self::TYPES; ++$classes) {
            for ($interfaces = 0; $interfaces + $classes <= self::TYPES; ++$interfaces) {
                for ($traits = 0; $traits + $interfaces + $classes <= self::TYPES; ++$traits) {
                    foreach (self::programs([], $interfaces, $traits, $classes) as $types) {
                        if (self::isConnected($types)) {
                            $programs['P' . count($programs)] = $types;
                        }
                    }
                }
            }
        }

        // What PHP refuses to load is no program.
        $before = array_filter(self::inChildren($programs, static function (string $namespace, array $types): array {
            $source = self::source($namespace, $types);
            eval(substr($source, 5));
            $declarations = [];
            foreach (array_keys($types) as $type) {
                if ($type[0] !== 'T' && method_exists($namespace . '\\' . $type, 'm')) {
                    // Each type has one line after the opening tag and the namespace.
                    $line = (new ReflectionMethod($namespace . '\\' . $type, 'm'))->getStartLine();
                    $declarations[$type] = array_keys($types)[$line - 3];
                }
            }

            return ['declarations' => $declarations, 'reached' => self::reached($namespace, array_fill_keys(array_keys($declarations), 'm'))];
        }));
        foreach (array_keys($before) as $namespace) {
            file_put_contents($this->root . '/src/' . $namespace . '.php', self::source($namespace, $programs[$namespace]));
        }

        $map = (new AgentMapBuilder())->build($this->root, ['src'], []);
        $files = $relations = [];
        foreach ($map->files as $file) {
            $files[$file->path][] = $file;
        }
        foreach ($map->relations as $relation) {
            $relations[$relation->file][] = $relation;
        }

        $renamed = [];
        $blocked = 0;
        foreach ($before as $namespace => ['declarations' => $declarations, 'reached' => $reached]) {
            $path = 'src/' . $namespace . '.php';
            // A plan reads the whole map, and no program knows another one.
            $own = new AgentMapIndex($map->schemaVersion, $map->root, $map->backend, $files[$path], $relations[$path] ?? [], fingerprint: $map->fingerprint);
            foreach ($programs[$namespace] as $type => ['method' => $method]) {
                if ($method === null) {
                    continue;
                }
                $plan = (new MethodRenamePlanner())->plan($own, $namespace . '\\' . $type . '::m', 'renamed');
                if ($plan->status !== MethodRenamePlan::STATUS_SAFE) {
                    ++$blocked;
                    continue;
                }
                $source = (string) file_get_contents($this->root . '/' . $path);
                foreach (array_reverse($plan->edits) as $edit) {
                    $source = substr_replace($source, $edit->replacement, $edit->startFilePos, $edit->endFilePos - $edit->startFilePos + 1);
                }
                $renamed[$namespace . '_' . $type] = [
                    'source' => str_replace('namespace ' . $namespace . ';', 'namespace ' . $namespace . '_' . $type . ';', $source),
                    'names' => array_map(static fn (string $owner): string => in_array('method:' . $namespace . '\\' . $owner . '::m', $plan->family, true) ? 'renamed' : 'm', $declarations),
                    'reached' => $reached,
                ];
            }
        }

        $after = self::inChildren($renamed, static function (string $namespace, array $program): array {
            eval(substr($program['source'], 5));

            return self::reached($namespace, $program['names']);
        });
        $broken = [];
        foreach ($renamed as $name => $program) {
            if ($after[$name] !== $program['reached']) {
                $broken[] = ($after[$name] === null ? 'PHP does not load' : 'A call reaches something else in') . "\n" . $program['source'];
            }
        }

        self::assertSame([], $broken, count($broken) . ' of ' . count($renamed) . ' safe plans break their program.');
        // Refusing every rename would pass too.
        self::assertGreaterThan(1000, count($renamed), $blocked . ' renames are not safe.');
    }

    /**
     * @param array<string, array{head: string, related: list<string>, traits: list<string>, method: ?string}> $types
     * @return Generator<int, array<string, array{head: string, related: list<string>, traits: list<string>, method: ?string}>>
     */
    private static function programs(array $types, int $interfaces, int $traits, int $classes): Generator
    {
        $kind = $interfaces > 0 ? 'I' : ($traits > 0 ? 'T' : 'C');
        if ($interfaces + $traits + $classes === 0) {
            yield $types;

            return;
        }

        $known = ['I' => [], 'T' => [], 'C' => []];
        foreach (array_keys($types) as $type) {
            $known[$type[0]][] = $type;
        }
        $name = $kind . count($known[$kind]);
        $body = "{ return '" . $name . "'; }";
        $bodies = ['public function m() ' . $body, 'protected function m() ' . $body, 'private function m() ' . $body];
        $variants = [];
        if ($kind === 'I') {
            foreach (self::subsets($known['I']) as $extends) {
                foreach ([null, 'public function m();'] as $method) {
                    $variants[] = ['head' => 'interface ' . $name . ($extends === [] ? '' : ' extends ' . implode(', ', $extends)), 'related' => $extends, 'traits' => [], 'method' => $method];
                }
            }
        } elseif ($kind === 'T') {
            foreach (self::subsets($known['T']) as $uses) {
                foreach ([null, 'abstract public function m();', ...$bodies] as $method) {
                    $variants[] = ['head' => 'trait ' . $name, 'related' => $uses, 'traits' => $uses, 'method' => $method];
                }
            }
        } else {
            foreach ([null, ...$known['C']] as $parent) {
                foreach (self::subsets($known['I']) as $implements) {
                    foreach (self::subsets($known['T']) as $uses) {
                        foreach ([['', null], ['abstract ', null], ['abstract ', 'abstract public function m();'], ...array_map(static fn (string $method): array => ['', $method], $bodies)] as [$abstract, $method]) {
                            $variants[] = [
                                'head' => $abstract . 'class ' . $name . ($parent === null ? '' : ' extends ' . $parent) . ($implements === [] ? '' : ' implements ' . implode(', ', $implements)),
                                'related' => [...($parent === null ? [] : [$parent]), ...$implements, ...$uses],
                                'traits' => $uses,
                                'method' => $method,
                            ];
                        }
                    }
                }
            }
        }
        foreach ($variants as $variant) {
            yield from self::programs([...$types, $name => $variant], $interfaces - (int) ($kind === 'I'), $traits - (int) ($kind === 'T'), $classes - (int) ($kind === 'C'));
        }
    }

    /**
     * @param list<string> $names
     * @return list<list<string>>
     */
    private static function subsets(array $names): array
    {
        $subsets = [[]];
        foreach ($names as $name) {
            foreach ($subsets as $subset) {
                $subsets[] = [...$subset, $name];
            }
        }

        return $subsets;
    }

    /** @param array<string, array{related: list<string>}> $types */
    private static function isConnected(array $types): bool
    {
        $group = [array_key_first($types) => true];
        do {
            $known = count($group);
            foreach ($types as $name => ['related' => $related]) {
                if (array_intersect_key($group, array_flip([$name, ...$related])) !== []) {
                    $group += array_fill_keys([$name, ...$related], true);
                }
            }
        } while (count($group) !== $known);

        return $known === count($types);
    }

    /** @param array<string, array{head: string, traits: list<string>, method: ?string}> $types */
    private static function source(string $namespace, array $types): string
    {
        $lines = ['<?php', 'namespace ' . $namespace . ';'];
        foreach ($types as ['head' => $head, 'traits' => $traits, 'method' => $method]) {
            $lines[] = $head . ' {' . ($traits === [] ? '' : ' use ' . implode(', ', $traits) . ';') . ($method === null ? '' : ' ' . $method) . ' }';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, string> $names name of the method, by the type that a call sees
     * @return array<string, string> the declaration that runs, by object and type that the call sees
     */
    private static function reached(string $namespace, array $names): array
    {
        $reached = [];
        foreach (array_keys($names) as $class) {
            $name = $namespace . '\\' . $class;
            if (!class_exists($name) || !(new ReflectionClass($name))->isInstantiable()) {
                continue;
            }
            $object = new $name();
            foreach ($names as $type => $method) {
                if (!is_a($object, $namespace . '\\' . $type)) {
                    continue;
                }
                try {
                    $seen = new ReflectionMethod($namespace . '\\' . $type, $method);
                    $reached[$class . ' as ' . $type] = ($seen->isPrivate() ? $seen : new ReflectionMethod($object, $method))->invoke($object);
                } catch (Throwable $error) {
                    $reached[$class . ' as ' . $type] = $error->getMessage();
                }
            }
        }

        return $reached;
    }

    /**
     * Runs the job for each item in a child process. PHP cannot catch the error of a class it refuses to load: the child
     * ends, the item has no result, and a new child goes on with the next one.
     *
     * @template T
     * @param array<string, T> $items
     * @param callable(string, T): array<string, mixed> $job
     * @return array<string, ?array<string, mixed>>
     */
    private static function inChildren(array $items, callable $job): array
    {
        $names = array_keys($items);
        $results = [];
        while (count($results) < count($names)) {
            $pipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: throw new RuntimeException('No pipe to the child process.');
            $child = pcntl_fork();
            if ($child === 0) {
                ini_set('display_errors', '0');
                ini_set('log_errors', '0');
                foreach (array_slice($names, count($results)) as $name) {
                    fwrite($pipe[1], json_encode($job($name, $items[$name]), JSON_THROW_ON_ERROR) . "\n");
                }
                // Neither PHPUnit nor a destructor of this process may run in the child.
                posix_kill(posix_getpid(), SIGKILL);
            }
            fclose($pipe[1]);
            while (($line = fgets($pipe[0])) !== false) {
                $results[$names[count($results)]] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            fclose($pipe[0]);
            pcntl_waitpid($child, $status);
            if (count($results) < count($names)) {
                $results[$names[count($results)]] = null;
            }
        }

        return $results;
    }
}
