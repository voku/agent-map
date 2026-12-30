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
        foreach (['\\', '::', '$', '()'] as $query) {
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
