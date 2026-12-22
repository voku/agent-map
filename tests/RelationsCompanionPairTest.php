<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\Index\SymbolEntry;

/**
 * A map is two files, and only a pair from one build may answer a relation question.
 *
 * A partial copy or restore leaves a pair whose source hashes all still match, so `stale` and
 * `refresh` reported it as current while `callers` missed real callers and `rename-plan` called
 * an incomplete plan safe.
 */
final class RelationsCompanionPairTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-pair-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        IndexReader::clearCache();
    }

    protected function tearDown(): void
    {
        IndexReader::clearCache();
        foreach (glob($this->root . '/*/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->root . '/*') ?: [] as $directory) {
            rmdir($directory);
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{AgentMapIndex}> */
    public static function otherBuilds(): iterable
    {
        yield 'other sources' => [self::map(sourceDigest: 'sha256:older')];
        // Same sources, so the source digest alone cannot tell these two apart.
        yield 'other backend' => [self::map(backend: 'simple-php-code-parser+structural-only')];
        yield 'other PHPStan configuration' => [self::map(configuration: 'sha256:other')];
    }

    #[DataProvider('otherBuilds')]
    public function testRelationsOfAnotherBuildAreRefused(AgentMapIndex $other): void
    {
        foreach (['json', 'toon'] as $format) {
            $file = $this->publish('new-' . $format, self::map(), $format);
            copy(dirname($this->publish('other-' . $format, $other, $format)) . '/php-relations.' . $format, dirname($file) . '/php-relations.' . $format);

            try {
                (new IndexReader())->read($file);
                self::fail('A ' . $format . ' pair from two builds must not answer relation questions.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('come from different builds', $exception->getMessage());
                self::assertStringContainsString('agent-map build', $exception->getMessage());
            }

            // An answer that needs no relations does not depend on the pair.
            self::assertCount(1, (new IndexReader())->readSections($file, ['files'])->files);
        }
    }

    public function testAnotherRecordedScopeIsStillTheSameBuild(): void
    {
        // The scope says how to rebuild the map. A refresh must be able to repair a wrong one.
        $file = $this->publish('new', self::map());
        copy(dirname($this->publish('other', self::map(paths: ['src/Service.php']))) . '/php-relations.json', dirname($file) . '/php-relations.json');

        self::assertCount(1, (new IndexReader())->read($file)->relations);
    }

    public function testATruncatedRelationsFileIsRefused(): void
    {
        $file = $this->publish('new', self::map());
        $relations = dirname($file) . '/php-relations.json';
        file_put_contents($relations, substr((string) file_get_contents($relations), 0, 200));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Relations companion .* cannot be read\. Rebuild the map/');
        (new IndexReader())->read($file);
    }

    public function testABuildThatPublishesAfterTheSymbolsWereReadIsReadAgain(): void
    {
        $before = dirname($this->publish('before', self::map(sourceDigest: 'sha256:older')));
        $after = dirname($this->publish('after', self::map()));

        $this->assertReadsTheNewMap($before, $after, publishOnOpen: 1);
    }

    /** @return iterable<string, array{int}> */
    public static function lateRelations(): iterable
    {
        // The first open is the read itself, the second one the check before the reader refuses the pair.
        yield 'published before the check' => [2];
        yield 'published shortly after the check' => [3];
    }

    #[DataProvider('lateRelations')]
    public function testABuildThatHasPublishedOnlyTheSymbolsIsReadAgain(int $publishOnOpen): void
    {
        // The writer replaces the symbols file first, so a reader can meet the new symbols and the old relations.
        $before = dirname($this->publish('before', self::map(sourceDigest: 'sha256:older')));
        $after = dirname($this->publish('after', self::map()));
        copy($after . '/php-symbols.json', $before . '/php-symbols.json');

        $this->assertReadsTheNewMap($before, $after, $publishOnOpen);
    }

    private function assertReadsTheNewMap(string $before, string $after, int $publishOnOpen): void
    {
        PublishDuringReadStream::register($before, $after, $publishOnOpen);
        try {
            $index = (new IndexReader())->read(PublishDuringReadStream::SCHEME . '://map/php-symbols.json');
        } finally {
            PublishDuringReadStream::unregister();
        }

        self::assertSame('sha256:src', $index->fingerprint?->sourceDigest);
        self::assertCount(1, $index->relations);
    }

    public function testReadingKeepsTheCollectorSetting(): void
    {
        $file = $this->publish('new', self::map());
        $enabled = gc_enabled();
        try {
            foreach ([true, false] as $setting) {
                $setting ? gc_enable() : gc_disable();
                IndexReader::clearCache();
                (new IndexReader())->read($file);
                self::assertSame($setting, gc_enabled());

                $refusal = '';
                try {
                    (new IndexReader())->read($this->root . '/missing.json');
                } catch (RuntimeException $exception) {
                    $refusal = $exception->getMessage();
                }
                self::assertStringContainsString('Index file not found', $refusal);
                self::assertSame($setting, gc_enabled());
            }
        } finally {
            $enabled ? gc_enable() : gc_disable();
        }
    }

    private function publish(string $directory, AgentMapIndex $map, string $format = 'json'): string
    {
        $file = $this->root . '/' . $directory . '/php-symbols.' . $format;
        (new IndexWriter())->write($map, $file, $format);

        return $file;
    }

    /** @param list<string> $paths */
    private static function map(
        string $sourceDigest = 'sha256:src',
        string $backend = 'simple-php-code-parser+phpstan',
        string $configuration = 'sha256:cfg',
        array $paths = ['src'],
    ): AgentMapIndex {
        return new AgentMapIndex(
            schemaVersion: '2.0',
            root: '/project',
            backend: $backend,
            files: [new FileEntry('src/Service.php', 'sha256:abc', 'App', [new SymbolEntry('class', 'Service', 'App\\Service', 3, 20)])],
            relations: [RelationEntry::create('method:Service::run', 'calls', ['method:Helper::call'], 'src/Service.php', 10, 10, 'phpstan_resolved')],
            diagnostics: [],
            fingerprint: new AnalysisFingerprint(
                phpStanVersion: '2.2.0',
                phpStanConfigSha256: $configuration,
                composerLockSha256: 'sha256:lock',
                sourceDigest: $sourceDigest,
                phpStanReference: 'ref',
                semanticScope: new SemanticScope($paths, [], []),
            ),
        );
    }
}
