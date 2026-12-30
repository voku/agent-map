<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\CliApplication;
use voku\AgentMap\Index\BuilderDigest;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;

/**
 * @phpstan-type Links array{type: string, schema_version: string, file: string, sha256: string, status: string, reason: ?string, declarations: list<array{id: string, kind: string, name: string, owner: ?string, text: string, line: int, column: int, line_end: int, usages: list<array{kind: string, file: string, line: int, source_id: string, code: string}>, usages_omitted: int}>, links: list<array{text: string, line: int, column: int, kind: string, certain: bool, targets: list<array{id: string, file: string, line: int}>}>, links_outside_map: int}
 */
final class FileLinksTest extends TestCase
{
    private const SHOP = <<<'PHP'
        <?php

        namespace App;

        use App\Model\{Order, Status};
        use App\Contract\Store as Storage;

        final class Shop
        {
            public function __construct(private Storage $store, private ?Order $last = null)
            {
            }

            public function sell(): Order
            {
                /* ä */ $order = new Order(Status::Open);
                $this->store->save($order);
                $this->last?->close(Order::LIMIT);
                $this->last = $order;
                $order->unknown();

                return helper(new \DateTimeImmutable(), $order);
            }
        }

        function helper(\DateTimeInterface $now, Order $order): Order
        {
            return $order;
        }

        PHP;

    private const ORDER = <<<'PHP'
        <?php

        namespace App\Model;

        enum Status { case Open; }

        trait Closes
        {
            public function close(int $limit): void
            {
            }
        }

        #[\AllowDynamicProperties]
        class Order
        {
            use Closes;

            public const LIMIT = 3;

            public function __construct(public Status $status)
            {
            }
        }

        PHP;

    private const STORE = <<<'PHP'
        <?php

        namespace App\Contract;

        use App\Model\Order;

        interface Store
        {
            public function save(Order $order): void;
        }

        final class Memory implements Store
        {
            #[\Override]
            public function save(Order $order): void
            {
                new class { public function hidden(): void {} };
            }
        }

        PHP;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-file-links-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Shop.php', self::SHOP);
        file_put_contents($this->root . '/src/Order.php', self::ORDER);
        file_put_contents($this->root . '/src/Store.php', self::STORE);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryNameLeadsToItsDeclaration(): void
    {
        $this->build();
        $links = $this->links('src/Shop.php');

        self::assertSame(['complete', null], [$links['status'], $links['reason']]);
        self::assertSame('sha256:' . hash('sha256', self::SHOP), $links['sha256']);
        self::assertSame([
            '5:16 Order type src/Order.php:15',
            '5:23 Status type src/Order.php:5',
            '6:5 App\Contract\Store type src/Store.php:7',
            '10:41 Storage type src/Store.php:7',
            '10:66 Order type src/Order.php:15',
            '14:29 Order type src/Order.php:15',
            // Columns count bytes, and the letter before this name takes two.
            '16:31 Order type src/Order.php:15',
            '16:37 Status type src/Order.php:5',
            '16:45 Open class_constant_access src/Order.php:5',
            '17:16 store property_access src/Shop.php:10',
            '17:23 save calls src/Store.php:9',
            '18:16 last property_access src/Shop.php:10',
            // The class only uses the trait, so the trait is where the method can be read.
            '18:23 close calls src/Order.php:9',
            '18:29 Order type src/Order.php:15',
            '18:36 LIMIT class_constant_access src/Order.php:19',
            '19:16 last property_access src/Shop.php:10',
            '22:16 helper calls src/Shop.php:26',
            '26:42 Order type src/Order.php:15',
            '26:57 Order type src/Order.php:15',
        ], array_map(
            static fn (array $link): string => $link['line'] . ':' . $link['column'] . ' ' . $link['text'] . ' ' . $link['kind'] . ' '
                . implode(',', array_map(static fn (array $target): string => $target['file'] . ':' . $target['line'], $link['targets'])),
            $links['links'],
        ));
        self::assertGreaterThanOrEqual(2, $links['links_outside_map'], 'the two date classes are not in the map');
    }

    public function testADeclarationListsWhereItIsUsedWithItsHeirsFirst(): void
    {
        $this->build();
        $save = $this->declaration($this->links('src/Store.php'), 'method:App\Contract\Store::save');

        self::assertSame(['method', 'save', 'App\Contract\Store', 9, 21, 9], [$save['kind'], $save['name'], $save['owner'], $save['line'], $save['column'], $save['line_end']]);
        self::assertSame([
            // The line of the name, not the one of the attribute above it.
            ['kind' => 'overrides', 'file' => 'src/Store.php', 'line' => 15, 'source_id' => 'method:App\Contract\Memory::save', 'code' => 'public function save(Order $order): void'],
            ['kind' => 'calls', 'file' => 'src/Shop.php', 'line' => 17, 'source_id' => 'method:App\Shop::sell', 'code' => '$this->store->save($order);'],
        ], $save['usages']);
    }

    public function testTheLimitCountsWhatItHides(): void
    {
        $this->build();
        $order = $this->declaration($this->links('src/Order.php', '--limit=1'), 'class:App\Model\Order');
        $all = $this->declaration($this->links('src/Order.php'), 'class:App\Model\Order');

        self::assertCount(1, $order['usages']);
        self::assertGreaterThan(1, count($all['usages']));
        self::assertSame(count($all['usages']) - 1, $order['usages_omitted']);
    }

    public function testMembersOfAnAnonymousClassAreNotDeclarations(): void
    {
        self::assertSame(
            ['interface Store', 'method save', 'class Memory', 'method save'],
            array_map(static fn (array $declaration): string => $declaration['kind'] . ' ' . $declaration['name'], $this->links('src/Store.php')['declarations']),
        );
    }

    public function testWithoutAMapTheDeclarationsAreStillThere(): void
    {
        $links = $this->links('src/Shop.php');

        self::assertSame(['partial', 'no_map', []], [$links['status'], $links['reason'], $links['links']]);
        self::assertSame(['Shop', '__construct', 'store', 'last', 'sell', 'helper'], array_column($links['declarations'], 'name'));
    }

    public function testAChangedTextKeepsItsTypesAndLosesItsMembers(): void
    {
        $this->build();
        file_put_contents($this->root . '/src/Shop.php', str_replace("namespace App;\n", "namespace App;\n\n// new\n", self::SHOP));
        $links = $this->links('src/Shop.php');

        self::assertSame(['partial', 'file_changed_since_map'], [$links['status'], $links['reason']]);
        self::assertSame(['type'], array_values(array_unique(array_column($links['links'], 'kind'))));
        self::assertSame(7, $links['links'][0]['line']);
    }

    public function testATargetInAChangedFileIsFoundInItsCurrentText(): void
    {
        $this->build();
        file_put_contents($this->root . '/src/Store.php', str_replace("interface Store\n", "// one\n// two\ninterface Store\n", self::STORE));

        $save = array_values(array_filter($this->links('src/Shop.php')['links'], static fn (array $link): bool => $link['text'] === 'save'));
        self::assertSame(11, $save[0]['targets'][0]['line']);

        // Half-written code of another file must not take this one down.
        file_put_contents($this->root . '/src/Store.php', "<?php\ninterface {");
        self::assertNotContains('save', array_column($this->links('src/Shop.php')['links'], 'text'));
    }

    public function testAMapOfOtherMappingCodeCanMissUsages(): void
    {
        $this->build();
        $index = MapArtifactPaths::forProject($this->root)->indexJson();
        foreach ([$index, MapArtifactPaths::relationsFileFor($index)] as $file) {
            $json = (string) file_get_contents($file);
            $older = str_replace(BuilderDigest::current(), 'sha256:' . str_repeat('0', 64), $json);
            self::assertNotSame($json, $older);
            file_put_contents($file, $older);
        }
        IndexReader::clearCache();
        $links = $this->links('src/Shop.php');

        self::assertSame(['partial', 'map_of_other_builder'], [$links['status'], $links['reason']]);
        self::assertContains('save', array_column($links['links'], 'text'));
    }

    public function testAStructuralMapSaysThatItKnowsNoMembers(): void
    {
        [$exit] = $this->invoke(['build', '--paths=src', '--backend=structural']);
        self::assertSame(0, $exit);
        $links = $this->links('src/Shop.php');

        self::assertSame(['partial', 'structural_only_map'], [$links['status'], $links['reason']]);
        self::assertContains('Order', array_column($links['links'], 'text'));
    }

    public function testAFileThatCannotBeReadIsAnError(): void
    {
        $outside = $this->root . '-outside.php';
        file_put_contents($outside, "<?php\n");
        symlink($outside, $this->root . '/src/Link.php');
        file_put_contents($this->root . '/src/Broken.php', "<?php\nclass {");
        file_put_contents($this->root . '/notes.md', "# Notes\n");
        try {
            foreach (['src/Missing.php', 'src/Link.php', $outside, '../' . basename($outside), 'src/Broken.php', 'notes.md', 'src'] as $path) {
                [$exit, $output] = $this->invoke(['file-links', $path, '--format=json']);
                self::assertSame([1, ''], [$exit, $output], $path);
            }
        } finally {
            unlink($outside);
        }
    }

    private function build(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Links of members need phpstan/phpstan.');
        }
        [$exit] = $this->invoke(['build', '--paths=src']);
        self::assertSame(0, $exit);
    }

    /** @return Links */
    private function links(string ...$arguments): array
    {
        [$exit, $output] = $this->invoke(['file-links', ...array_values($arguments), '--format=json']);
        self::assertSame(0, $exit);
        /** @var Links $links */
        $links = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $links;
    }

    /**
     * @param Links $links
     * @return array{id: string, kind: string, name: string, owner: ?string, text: string, line: int, column: int, line_end: int, usages: list<array{kind: string, file: string, line: int, source_id: string, code: string}>, usages_omitted: int}
     */
    private function declaration(array $links, string $id): array
    {
        foreach ($links['declarations'] as $declaration) {
            if ($declaration['id'] === $id) {
                return $declaration;
            }
        }
        self::fail('Not declared: ' . $id);
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function invoke(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new CliApplication())->run(['agent-map', ...$arguments, '--root=' . $this->root]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }
}
