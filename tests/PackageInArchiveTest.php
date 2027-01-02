<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use FilesystemIterator;
use PharData;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;

/** agent-loop is also released as one file, in which PHP reads this package. Node.js cannot read anything in there. */
final class PackageInArchiveTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $compiler = dirname(__DIR__) . '/node_modules/typescript';
        if (ToolProcess::find('node') === null || !is_file($compiler . '/package.json')) {
            getenv('AGENT_MAP_REQUIRE_TYPESCRIPT') === '1' ? self::fail('TypeScript is missing.') : self::markTestSkipped('Run `npm ci`.');
        }
        $this->root = sys_get_temp_dir() . '/agent-map-archive-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/project/web', 0o775, true);
        mkdir($this->root . '/tmp');
        file_put_contents($this->root . '/project/tsconfig.json', '{"compilerOptions": {"types": []}, "include": ["web"]}');
        file_put_contents($this->root . '/project/web/cart.ts', "export function total(): number {\n    return 1;\n}\n");
        file_put_contents($this->root . '/project/web/page.ts', "import { total } from './cart';\n\nexport function page(): number {\n    return total();\n}\n");

        $package = dirname(__DIR__);
        $archive = $this->root . '/package.tar';
        (new PharData($archive))->buildFromDirectory($package, '#^' . preg_quote($package, '#') . '/(src|resources)/#');
        file_put_contents($this->root . '/agent-map.php', sprintf(<<<'PHP'
            <?php
            require %s;
            spl_autoload_register(static function (string $class): void {
                $file = %s . str_replace('\\', '/', substr($class, strlen('voku\\AgentMap\\'))) . '.php';
                if (str_starts_with($class, 'voku\\AgentMap\\') && is_file($file)) {
                    require $file;
                }
            }, prepend: true);
            exit((new voku\AgentMap\Cli\CliApplication())->run($argv));
            PHP, var_export($package . '/vendor/autoload.php', true), var_export('phar://' . $archive . '/src/', true)));
    }

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testReadsTypeScriptAndAsksItsCompiler(): void
    {
        $this->agentMap('build', '--paths=web', '--languages=typescript', '--backend=structural');
        self::assertStringContainsString('web/page.ts', $this->agentMap('callers', 'web/cart.ts#total'));
        $plan = json_decode($this->agentMap('function-rename-plan', 'web/cart.ts#total', 'sum', '--format=json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($plan);
        self::assertSame('safe', $plan['status']);
        self::assertCount(3, (array) $plan['edits']);
        self::assertSame(['.', '..'], scandir($this->root . '/tmp'), 'nothing stays behind');
    }

    private function agentMap(string $command, string ...$arguments): string
    {
        $run = ToolProcess::run([
            'env',
            'TMPDIR=' . $this->root . '/tmp',
            TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV . '=' . dirname(__DIR__) . '/node_modules/typescript',
            PHP_BINARY,
            $this->root . '/agent-map.php',
            $command,
            ...array_values($arguments),
        ], '', 60, $this->root . '/project');
        self::assertSame(0, $run->exitCode, $run->output . $run->error);

        return $run->output;
    }
}
