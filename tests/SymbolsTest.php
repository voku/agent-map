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
 * @phpstan-type Matches array{type: string, schema_version: string, query: string, status: string, reason: ?string, symbols: list<array{id: string, kind: string, name: string, owner: ?string, file: string, line: int}>, symbols_omitted: int}
 */
final class SymbolsTest extends TestCase
{
    private const SERVICE = <<<'PHP'
        <?php

        namespace App\Service;

        #[\AllowDynamicProperties]
        final class UserService
        {
            public const LIMIT = 3;

            private int $found = 0;

            public function find(): int
            {
                return $this->found;
            }

            public function findAll(): int
            {
                return self::LIMIT;
            }
        }

        interface UserServiceFactory
        {
        }

        function useService(): void
        {
        }

        PHP;

    private const OTHER = <<<'PHP'
        <?php

        namespace App\Other;

        final class UnusedStore
        {
            public function find(): int
            {
                return 1;
            }
        }

        PHP;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-symbols-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/UserService.php', self::SERVICE);
        file_put_contents($this->root . '/src/UnusedStore.php', self::OTHER);
        $this->build('structural');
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

    public function testTheBestNameComesFirst(): void
    {
        self::assertSame(['UserService', 'UserServiceFactory'], $this->names('UserService'));
        self::assertSame(['UserService', 'UserServiceFactory'], $this->names('userservice'));
        self::assertSame(['useService', 'UserService', 'UserServiceFactory'], $this->names('serv'));
        self::assertSame(['UnusedStore', 'UserService', 'UserServiceFactory', 'useService'], $this->names('US'));
        self::assertSame(['UserServiceFactory'], $this->names('UsSeFa'));
        self::assertSame(['UnusedStore'], $this->names('UnSt'));
        self::assertSame(['useService', 'UserService', 'UserServiceFactory'], $this->names('usSe'));
        self::assertSame([], $this->names('Nowhere'));
    }

    /** Each name stands before a shorter one that fits worse, so every step of the order counts. */
    public function testEveryStepOfTheOrder(): void
    {
        $this->write('Order.php', <<<'PHP'
            namespace A { class USSE {} class UserSessionList {} class ussettle {} class MUsSe {} }
            namespace B { class UsSettingsCollection {} class Holder { function UsSe() {} } }
            namespace Z { trait UsSe {} }
            PHP);
        $this->build('structural');

        self::assertSame(
            ['trait:Z\UsSe', 'method:B\Holder::UsSe', 'class:A\USSE', 'class:B\UsSettingsCollection', 'class:A\UserSessionList', 'class:A\ussettle', 'class:A\MUsSe'],
            array_values(array_filter($this->ids('UsSe'), static fn (string $id): bool => !str_contains($id, ':App\\Service\\'))),
        );
    }

    public function testTheOwnerOfAMemberCountsMoreThanItsName(): void
    {
        $this->write('Shops.php', 'class Shop { function refind() {} } class ShopList { function find() {} }');
        $this->build('structural');

        self::assertSame(['method:Shop::refind', 'method:ShopList::find'], $this->ids('Shop::find'));
    }

    public function testANamespaceOfAnOwnerCounts(): void
    {
        $this->write('Bases.php', 'namespace App\A { class Base { function name() {} } } namespace App\B { class Base { function name() {} } } namespace A\App\B { class Base { function name() {} } }');
        $this->build('structural');

        self::assertSame(['method:App\B\Base::name', 'method:A\App\B\Base::name'], $this->ids('App\B\Base::name'));
        self::assertSame(['class:App\B\Base', 'class:A\App\B\Base'], $this->ids('App\B\Base'));
        self::assertSame([], $this->ids('App\Z\Base::name'));
        self::assertCount(3, $this->ids('Base::name'));
    }

    public function testAPropertyOfATraitIsFoundInTheTrait(): void
    {
        $this->write('Inner.php', 'namespace T; trait Inner { protected $deep = 1; }');
        $this->write('Loggy.php', 'namespace T; trait Loggy { use Inner; protected $logged = []; }');
        $this->write('Users.php', 'namespace T; class One { use Loggy; private $own = 1; function f() { return $this->logged; } } class Two { use Loggy; }');
        $this->build('phpstan');

        foreach (['logged', '$logged', 'Loggy::logged', 'One::logged'] as $query) {
            $symbols = $this->search($query)['symbols'];
            self::assertSame([['property:T\Loggy::$logged', 'T\Loggy', 'src/Loggy.php']], array_map(static fn (array $symbol): array => [$symbol['id'], $symbol['owner'], $symbol['file']], $symbols), $query);
        }
        self::assertSame(['property:T\Inner::$deep'], $this->ids('deep'));
        self::assertSame(['property:T\One::$own'], $this->ids('own'));
    }

    public function testAMapFromBeforeARenameDoesNotReadTheWholeProject(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->write(sprintf('Many%02d.php', $i), sprintf('class Many%02d { function lookedFor() {} }', $i));
        }
        $this->build('structural');
        for ($i = 0; $i < 60; ++$i) {
            $this->write(sprintf('Many%02d.php', $i), sprintf('class Many%02d { function renamed() {} }', $i));
        }
        // Files without the name are not even parsed, so all of them can be looked at.
        $matches = $this->search('lookedFor');
        self::assertSame(['structural_only_map', [], 0], [$matches['reason'], $matches['symbols'], $matches['symbols_omitted']]);

        for ($i = 0; $i < 60; ++$i) {
            $this->write(sprintf('Many%02d.php', $i), sprintf('class Many%02d { function renamed() { return $this->lookedFor(); } }', $i));
        }
        $matches = $this->search('lookedFor');
        self::assertSame(['partial', 'too_many_files', [], 20], [$matches['status'], $matches['reason'], $matches['symbols'], $matches['symbols_omitted']]);
    }

    public function testAnonymousClassesDoNotHideANamedOne(): void
    {
        for ($i = 0; $i < 45; ++$i) {
            $this->write(sprintf('move%02d.php', $i), 'return new class { protected $connection = "pg"; function up() { return $this->connection; } };');
        }
        $this->write('Order.php', 'namespace App; class Order { protected $connection = "pg"; }');
        $this->build('phpstan');

        $matches = $this->search('connection');
        self::assertSame(['complete', 0, ['property:App\Order::$connection']], [$matches['status'], $matches['symbols_omitted'], array_column($matches['symbols'], 'id')]);
    }

    public function testAPropertyOfATraitIsNotOneMoreForEveryClass(): void
    {
        $this->write('Clock.php', 'trait Clock { private $clockOffset = 1; private $clockOffsetMax = 2; }');
        $this->write('Users.php', 'class One { use Clock; } class Two { use Clock; } class Three { use Clock; }');
        $this->build('phpstan');

        $matches = $this->search('clockOffset', '--limit=1');
        self::assertSame(['property:Clock::$clockOffset'], array_column($matches['symbols'], 'id'));
        // The other property has not been looked up: once for the trait and once for each class.
        self::assertSame(4, $matches['symbols_omitted']);
        self::assertSame(0, $this->search('clockOffset', '--limit=2')['symbols_omitted']);
    }

    public function testAFunctionDoesNotHideATypeOfItsName(): void
    {
        $this->write('a_functions.php', 'namespace N; function user() {}');
        $this->write('b_class.php', 'namespace N; class user { function go() {} }');
        $this->build('structural');

        self::assertSame(['class:N\user', 'function:N\user'], $this->ids('N\user'));
        self::assertSame(['method:N\user::go'], $this->ids('user::go'));
    }

    public function testTheKindIsWhatTheTextSays(): void
    {
        $this->write('Suit.php', 'enum Suit { case Hearts; const Best = self::Hearts; }');
        $this->build('phpstan');

        self::assertSame(['enum_case', 'class_constant'], [$this->search('Hearts')['symbols'][0]['kind'], $this->search('Best')['symbols'][0]['kind']]);
        // On the way to `Suit::` and `$suit->`.
        self::assertSame(['Suit', 'Suit'], [$this->names('Suit:')[0], $this->names('Suit-')[0]]);
    }

    public function testMarkdownHasTheMatches(): void
    {
        [$exit, $output] = $this->invoke(['symbols', 'UserServiceF', '--format=markdown']);

        self::assertSame([0, "## Symbols\n\nPartial: structural_only_map\nsrc/UserService.php:23  interface:App\\Service\\UserServiceFactory\n"], [$exit, $output]);
    }

    public function testAMemberIsFoundAloneAndByItsOwner(): void
    {
        $this->build('phpstan');
        self::assertSame(['find', 'find', 'found', 'findAll', 'UserServiceFactory'], $this->names('f'));
        self::assertSame(['App\Service\UserService', 'App\Service\UserService'], array_column($this->search('UserService::find')['symbols'], 'owner'));
        self::assertSame(['find', 'findAll'], $this->names('UserService::find'));
        self::assertSame(['find'], $this->names('UnusedStore->find()'));
        self::assertSame(['find', 'LIMIT', 'found', 'findAll'], $this->names('\App\Service\UserService::'));
        self::assertSame(['find', 'find'], array_slice($this->names('::find'), 0, 2));
        self::assertSame(['found'], $this->names('$found'));
    }

    public function testANamespaceMeansTypesAndFunctions(): void
    {
        self::assertSame(['UserService', 'UserServiceFactory'], $this->names('Service\User'));
        self::assertSame(['UnusedStore'], $this->names('App\Other\\'));
    }

    public function testASymbolSaysWhereItIsNow(): void
    {
        $this->build('phpstan');
        $limit = $this->search('LIMIT')['symbols'][0];
        self::assertSame(['id' => 'class_constant:App\Service\UserService::LIMIT', 'kind' => 'class_constant', 'name' => 'LIMIT', 'owner' => 'App\Service\UserService', 'file' => 'src/UserService.php', 'line' => 8], $limit);
        self::assertSame(['class', 6], [$this->search('UserService')['symbols'][0]['kind'], $this->search('UserService')['symbols'][0]['line']]);

        // Edited after the build: lines move, and what is gone is not offered.
        file_put_contents($this->root . '/src/UserService.php', str_replace(['final class', 'findAll'], ["// one\n// two\nfinal class", 'everything'], self::SERVICE));
        self::assertSame(8, $this->search('UserService')['symbols'][0]['line']);
        self::assertSame(['find', 'find'], $this->names('find'));
        file_put_contents($this->root . '/src/UserService.php', "<?php\nclass {");
        self::assertSame(['find'], $this->names('find'));
    }

    public function testTheLimitCountsTheRest(): void
    {
        $this->build('phpstan');
        $matches = $this->search('e', '--limit=2');

        self::assertCount(2, $matches['symbols']);
        self::assertGreaterThan(0, $matches['symbols_omitted']);
        self::assertSame(['symbol_matches', '1.0', 'complete', null], [$matches['type'], $matches['schema_version'], $matches['status'], $matches['reason']]);
    }

    public function testItSaysWhatTheMapCannotKnow(): void
    {
        $index = MapArtifactPaths::forProject($this->root)->indexJson();
        foreach ([$index, MapArtifactPaths::relationsFileFor($index)] as $file) {
            file_put_contents($file, str_replace(BuilderDigest::current(), 'sha256:' . str_repeat('0', 64), (string) file_get_contents($file)));
        }
        IndexReader::clearCache();
        $older = $this->search('UserService');
        self::assertSame(['partial', 'map_of_other_builder', 2], [$older['status'], $older['reason'], count($older['symbols'])]);

        unlink($index);
        IndexReader::clearCache();
        $none = $this->search('UserService');
        self::assertSame(['partial', 'no_map', []], [$none['status'], $none['reason'], $none['symbols']]);
    }

    public function testAStructuralMapSaysThatNamesAreMissing(): void
    {
        $matches = $this->search('LIMIT');

        self::assertSame(['partial', 'structural_only_map', []], [$matches['status'], $matches['reason'], $matches['symbols']]);
        self::assertSame(['find', 'find'], array_slice($this->names('find'), 0, 2));
    }

    public function testNothingToLookForIsAnError(): void
    {
        // Only the name counts, not what stands in the parentheses after it.
        self::assertSame(['find'], $this->names('UnusedStore::find(' . str_repeat('a', 300) . ')'));
        foreach (['\\', '::', '$', '()', str_repeat('A', 201)] as $query) {
            self::assertSame([1, ''], $this->invoke(['symbols', $query, '--format=json']), $query);
        }
    }

    private function build(string $backend): void
    {
        if ($backend === 'phpstan' && !PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('Properties and constants need phpstan/phpstan.');
        }
        [$exit] = $this->invoke(['build', '--paths=src', '--backend=' . $backend]);
        self::assertSame(0, $exit);
        IndexReader::clearCache();
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->root . '/src/' . $name, "<?php\n" . $code . "\n");
    }

    /** @return list<string> */
    private function ids(string ...$arguments): array
    {
        return array_column($this->search(...$arguments)['symbols'], 'id');
    }

    /** @return list<string> */
    private function names(string ...$arguments): array
    {
        return array_column($this->search(...$arguments)['symbols'], 'name');
    }

    /** @return Matches */
    private function search(string ...$arguments): array
    {
        [$exit, $output] = $this->invoke(['symbols', ...array_values($arguments), '--format=json']);
        self::assertSame(0, $exit);
        /** @var Matches $matches */
        $matches = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $matches;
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
