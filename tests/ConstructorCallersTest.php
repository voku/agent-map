<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;

/**
 * `new Foo()` is an `instantiates` relation to the class, not a call to `Foo::__construct`. `callers` and `callees`
 * read only `calls`, so a constructor with real instantiation sites answered "No matches" on a semantic map.
 */
final class ConstructorCallersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Instantiation relations need phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-map-ctor-callers-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Base.php', "<?php\n\nnamespace App;\n\nclass Base\n{\n    public function __construct(public int \$value)\n    {\n    }\n\n    public static function wrap(int \$value): self\n    {\n        return \$value > 0 ? new Child(\$value) : new self(\$value);\n    }\n}\n");
        file_put_contents($this->root . '/src/Child.php', "<?php\n\nnamespace App;\n\nfinal class Child extends Base\n{\n}\n");
        file_put_contents($this->root . '/src/Own.php', "<?php\n\nnamespace App;\n\nfinal class Own extends Base\n{\n    public function __construct()\n    {\n        parent::__construct(1);\n    }\n\n    public static function make(): self\n    {\n        return new self();\n    }\n}\n");
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testConstructorCallersIncludeInstantiationsOfTheClassAndOfSubclassesInheritingIt(): void
    {
        $this->invoke(['build', '--paths=src']);

        [$exit, $callers] = $this->invoke(['callers', 'App\Base::__construct', '--format=json']);
        self::assertSame(0, $exit);
        $sites = [];
        foreach ($callers['relations'] as $relation) {
            $sites[] = $relation['kind'] . ' ' . $relation['source_id'] . ' -> ' . $relation['target_ids'][0];
        }
        sort($sites);
        self::assertSame([
            'calls method:App\Own::__construct -> method:App\Base::__construct',
            'instantiates method:App\Base::wrap -> class:App\Base',
            'instantiates method:App\Base::wrap -> class:App\Child',
        ], $sites, '`new Own()` runs its own constructor and is not a caller of the parent constructor');

        [$exit, $callees] = $this->invoke(['callees', 'App\Base::wrap', '--format=json']);
        self::assertSame(0, $exit);
        $targets = [];
        foreach ($callees['relations'] as $relation) {
            $targets[] = $relation['target_ids'][0];
        }
        sort($targets);
        self::assertSame(['class:App\Base', 'class:App\Child'], $targets);
    }

    public function testASubclassWhoseTraitSuppliesAConstructorIsNotACallerOfTheParentConstructor(): void
    {
        // `new Traited()` runs the trait's constructor, and a constructor composed from a trait of a trait replaces it
        // too. A trait without a constructor leaves the inherited one in place.
        file_put_contents($this->root . '/src/Traits.php', "<?php\n\nnamespace App;\n\ntrait BuildsItself\n{\n    public function __construct()\n    {\n    }\n}\n\ntrait Wraps\n{\n    use BuildsItself;\n}\n\ntrait Labels\n{\n    public function label(): string\n    {\n        return 'x';\n    }\n}\n");
        file_put_contents($this->root . '/src/Users.php', "<?php\n\nnamespace App;\n\nfinal class Traited extends Base\n{\n    use BuildsItself;\n}\n\nfinal class Nested extends Base\n{\n    use Wraps;\n}\n\nfinal class Labelled extends Base\n{\n    use Labels;\n}\n\nfinal class Factory\n{\n    public function all(): array\n    {\n        return [new Traited(), new Nested(), new Labelled(1)];\n    }\n}\n");
        $this->invoke(['build', '--paths=src']);

        [$exit, $callers] = $this->invoke(['callers', 'App\Base::__construct', '--format=json']);
        self::assertSame(0, $exit);
        $instantiated = [];
        foreach ($callers['relations'] as $relation) {
            if ($relation['kind'] === 'instantiates') {
                $instantiated[] = $relation['target_ids'][0];
            }
        }
        sort($instantiated);
        self::assertSame(['class:App\Base', 'class:App\Child', 'class:App\Labelled'], $instantiated);
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function invoke(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new AgentMapApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true);

        return [$exit, is_array($decoded) ? $decoded : []];
    }
}
