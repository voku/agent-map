<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentMap\Navigate\FileLinkInspector;
use voku\AgentMap\Navigate\LoadedFiles;

final class LoadedFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-map-loaded-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @param list<string> $files
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testReadsWhatAFileLoads(string $path, string $source, array $files, array $expected): void
    {
        foreach ($files as $file) {
            $this->write($file, $file === 'package.json' ? '{"dependencies":{"react":"1","@scope/ui":"1"},"devDependencies":{"@types/jquery":"1"}}' : '');
        }
        $result = (new LoadedFiles($this->root))->of($path, $source);

        $actual = [];
        foreach ($result['found'] as $found) {
            self::assertSame($found['text'], substr(explode("\n", $source)[$found['line'] - 1], $found['column'] - 1, strlen($found['text'])));
            $actual[] = $found['kind'] . ' ' . $found['text'] . ($found['certain'] ? ' -> ' : ' ~> ') . implode(',', $found['files']);
        }
        foreach ($result['unresolved'] as $unresolved) {
            $actual[] = $unresolved['reason'] . ' ' . $unresolved['text'];
        }
        if ($result['outside'] > 0) {
            $actual[] = 'outside ' . $result['outside'];
        }
        self::assertSame($expected, $actual);
    }

    /** @return iterable<string, array{string, string, list<string>, list<string>}> */
    public static function texts(): iterable
    {
        yield 'text in a page is no markup' => ['i.html', <<<'HTML'
            <!-- <base href="/x/"> --><textarea><script src="b.js"></script></textarea><script src="a.js"></script>
            HTML, ['a.js', 'b.js', 'x/a.js'], ['script a.js -> a.js']];
        yield 'a base moves the addresses' => ['i.html', '<base href="/x/"><script src="a.js"></script>', ['a.js', 'x/a.js'], ['script a.js ~> a.js,x/a.js']];
        yield 'built files' => ['i.html', '<script src="/build/a.js"></script><script src="/assets/../js/b.js"></script>',
            ['build/a.js', 'js/b.js'], ['script /build/a.js ~> build/a.js', 'script /assets/../js/b.js ~> js/b.js']];
        yield 'expressions of Svelte before the address' => ['A.svelte', '<img on:click={() => { go("}") }} {...rest} src="./a.png">', ['a.png'], ['asset ./a.png -> a.png']];
        yield 'plain stylesheet' => ['a.css', '@import "base"; @import "b"; x{background:url("a&amp;b.png")}', ['base.scss', 'b.css', 'a&b.png'],
            ['stylesheet b -> b.css', 'no_such_file base', 'no_such_file a&amp;b.png']];
        yield 'settings of a Sass module' => ['a.scss', '@use "lib" with ($a: #222, $font: "Helvetica"); @import "lib", "two";',
            ['lib.scss', 'Helvetica.scss', 'two.scss'], ['stylesheet lib -> lib.scss', 'stylesheet lib -> lib.scss', 'stylesheet two -> two.scss']];
        yield 'fragment, expression and JSX' => ['a.jsx', 'import "./b.js#v1"; import(["./b.js"][0]); const a = <p><b>x</b>{require("./b.js")}</p>;', ['b.js'],
            ['import ./b.js#v1 -> b.js', 'import ./b.js -> b.js', 'dynamic import']];
        yield 'page' => ['web/index.html', <<<'HTML'
            <!-- <script src="old.js"></script> -->
            <link rel="stylesheet" href="css/app.css?v=3"><link rel=canonical href="other.html">
            <LINK HREF='css/a&amp;b.css' REL="alternate stylesheet">
            <script src=js/app.js defer></script><script src="https://cdn.example/x.js"></script>
            <img alt="a > b" src="my%20logo.png"><img src="data:image/png;base64,x"><a href="page.html">
            <script src="gone.js"></script><script src="%base%/x.js"></script><script type="application/json">import "./js/app.js"</script>
            <script type="module">
              import { run } from './js/app.js';
            </script>
            <style>body { background: url("my%20logo.png") }</style>
            HTML,
            ['web/css/app.css', 'web/css/a&b.css', 'web/js/app.js', 'web/my logo.png', 'web/other.html', 'web/page.html', 'web/old.js'],
            [
                'stylesheet css/app.css?v=3 -> web/css/app.css', 'stylesheet css/a&amp;b.css -> web/css/a&b.css', 'script js/app.js -> web/js/app.js',
                'asset my%20logo.png -> web/my logo.png', 'import ./js/app.js -> web/js/app.js', 'asset my%20logo.png -> web/my logo.png',
                'no_such_file gone.js', 'dynamic %base%/x.js', 'outside 1',
            ],
        ];
        yield 'an address from the web root is never certain' => ['public/a/index.html', '<script src="/js/app.js"></script>',
            ['public/js/app.js', 'old/js/app.js', 'public/xjs/app.js'], ['script /js/app.js ~> old/js/app.js,public/js/app.js']];
        yield 'a base moves every address' => ['web/index.html', '<base href="/x/"><script src="app.js"></script>',
            ['web/app.js', 'x/app.js'], ['script app.js ~> web/app.js,x/app.js']];
        yield 'twig' => ['templates/base.html.twig', <<<'TWIG'
            {# <script src="js/app.js"></script> #}
            <script {% if a == "b" %}defer{% endif %} src="js/app.js"></script>
            <link rel="stylesheet" href="{{ asset("app.css") }}">
            TWIG, ['public/js/app.js'], ['script js/app.js ~> public/js/app.js', 'dynamic {{ asset("app.css") }}']];
        yield 'php page' => ['view/head.php', <<<'PHP'
            <?php $x = '<script src="no.js"></script>'; ?>
            <script <?= $defer ?> src="js/app.js?<?= $v ?>"></script>
            <script src="js/app.js"></script>
            PHP, ['public/js/app.js', 'no.js'], ['script js/app.js ~> public/js/app.js', 'dynamic js/app.js?']];
        yield 'css' => ['css/app.css', <<<'CSS'
            /* @import "gone.css"; */
            @import "base.css" layer("x");
            @import url(print.css) print;
            @font-face { src: url('../font/a.woff2?#iefix') format("woff2"), url(#svg), url(data:x) }
            a::after { content: "base.css" }
            CSS, ['css/base.css', 'css/print.css', 'font/a.woff2'],
            ['stylesheet base.css -> css/base.css', 'stylesheet print.css -> css/print.css', 'asset ../font/a.woff2?#iefix -> font/a.woff2']];
        yield 'scss' => ['css/app.scss', <<<'SCSS'
            // @use "gone";
            @use "sass:math";
            @use "part/colors" with ($a: "part/sizes");
            @import "one", "two";
            @import "~react/x"; @import "missing"; @import "#{$theme}/x"; @import "@scope/ui/x";
            a { background: url(a.png) }
            SCSS, ['css/part/_colors.scss', 'css/part/_sizes.scss', 'css/one.scss', 'css/two/_index.scss', 'css/a.png', 'package.json'],
            [
                'stylesheet part/colors -> css/part/_colors.scss', 'stylesheet one -> css/one.scss', 'stylesheet two -> css/two/_index.scss',
                'asset a.png ~> css/a.png', 'no_such_file missing', 'dynamic #{$theme}/x', 'outside 3',
            ]];
        yield 'script' => ['src/app.ts', <<<'TS'
            // import './gone';
            import './side.css';
            import React, { type A as B } from "react";
            import type { T } from './types';
            import {
              one,
            } from './dir';
            export * as x from './both'
            export { y } from './compiled.js';
            const re = /['"`]import "\/gone"/g, text = "import './gone'", t = `import './gone' ${await import('./lazy')} ${`x`}`;
            const half = total / 2; require('fs'); x.require('./gone'); require(name);
            import u from '@/util'; import j from 'jquery'; import ui from '@scope/ui/button';
            new Worker(new URL('./worker.js', import.meta.url));
            export const from = 'x';
            const el = <p>Don't stop</p>;
            import last from './last.vue?raw';
            TS,
            ['src/side.css', 'src/types.ts', 'src/dir/index.ts', 'src/both.ts', 'src/both.js', 'src/compiled.ts', 'src/lazy.tsx', 'src/worker.js', 'src/last.vue', 'package.json'],
            [
                'import ./side.css -> src/side.css', 'import ./types -> src/types.ts', 'import ./dir -> src/dir/index.ts',
                'import ./both ~> src/both.ts,src/both.js', 'import ./compiled.js -> src/compiled.ts', 'import ./lazy -> src/lazy.tsx',
                'asset ./worker.js -> src/worker.js', 'import ./last.vue?raw -> src/last.vue', 'dynamic require', 'unknown_name @/util', 'outside 4',
            ]];
        yield 'component' => ['src/A.vue', <<<'VUE'
            <template><img src="./a.png"><img :src="b"><img src="/c.png"><img src="@/d.png"><img src={e}></template>
            <script setup lang="ts">import B from './B.vue'</script>
            <style lang="scss">@use "./vars";</style>
            VUE, ['src/a.png', 'public/c.png', 'src/B.vue', 'src/_vars.scss'],
            ['asset ./a.png -> src/a.png', 'asset /c.png ~> public/c.png', 'import ./B.vue -> src/B.vue', 'stylesheet ./vars -> src/_vars.scss', 'unknown_name @/d.png', 'dynamic {e}']];
        yield 'blocks of a component without a body' => ['src/A.vue', '<template src="./a.html" /><style src="./a.css" /><script src="./a.js" /><script>import "./b.js"</script>',
            ['src/a.html', 'src/a.css', 'src/a.js', 'src/b.js'],
            ['asset ./a.html -> src/a.html', 'stylesheet ./a.css -> src/a.css', 'script ./a.js -> src/a.js', 'import ./b.js -> src/b.js']];
        yield 'a template of a page has no address' => ['i.html', '<template src="a.html"></template><script src="a.js" />', ['a.html', 'a.js'], ['script a.js -> a.js']];
        yield 'a longer tag does not end a script' => ['i.html', '<script>x = "</scriptfoo>"; import "./a.js"</script ><script src="b.js"></script>', ['a.js', 'b.js'],
            ['import ./a.js -> a.js', 'script b.js -> b.js']];
        yield 'an address that PHP takes for false' => ['i.html', '<img src="0">', ['0'], ['asset 0 -> 0']];
        yield 'a block of Svelte is no comment' => ['src/A.svelte', '{#if a}<img src="./a.png">{/if}<p>#}</p>', ['src/a.png'], ['asset ./a.png -> src/a.png']];
        yield 'a type before an import' => ['a.ts', "export type { A }\nimport b from './b'\nexport { c as import } from './c'", ['b.ts', 'c.ts'],
            ['import ./b -> b.ts', 'import ./c -> c.ts']];
        yield 'outside of the project' => ['app.js', "import '../secret.js'; import './node_modules/x/x.js'; import './.hidden/a.js'",
            ['node_modules/x/x.js', '.hidden/a.js'], ['import ./.hidden/a.js -> .hidden/a.js', 'outside 2']];
    }

    public function testReadsBehindVeryLongParts(): void
    {
        $this->write('a.css', '');
        $long = str_repeat("ab' ", 1_000_000);
        $files = new LoadedFiles($this->root);

        foreach ([
            'x.css' => "/* {$long} */ @import 'a.css';",
            'x.html' => "<!-- {$long} --><link rel=stylesheet href='a.css'>",
            'x.twig' => "{# {$long} #}<link rel=stylesheet href='a.css'>",
            'x.js' => "/* {$long} */ x = `{$long}`; import './a.css'",
        ] as $path => $source) {
            self::assertSame([['a.css']], array_column($files->of($path, $source)['found'], 'files'), $path);
        }
    }

    public function testNamesTheFilesThatLoadAFile(): void
    {
        $this->write('web/index.html', "<html>\n<script src=\"js/app.js\"></script>\n<script src=\"js/app.js\"></script>");
        $this->write('web/other.html', '<p>app</p>');
        $this->write('view/head.php', '<?php echo 1; ?><script src="/js/app.js"></script>');
        $this->write('web/js/main.js', "import './app';");
        $this->write('web/js/app.js', "import './dir'; import './app.js';");
        $this->write('web/js/dir/index.js', '');
        $this->write('node_modules/x/index.js', "import '../../web/js/app.js'");
        $this->write('.agent/tree/view/head.php', '<script src="/js/app.js"></script>');
        $this->write('.agent/tree/.git', 'gitdir: x');
        $files = new LoadedFiles($this->root);

        self::assertSame([
            ['kind' => 'script', 'file' => 'view/head.php', 'line' => 1, 'certain' => false, 'code' => '<?php echo 1; ?><script src="/js/app.js"></script>'],
            ['kind' => 'script', 'file' => 'web/index.html', 'line' => 2, 'certain' => true, 'code' => '<script src="js/app.js"></script>'],
            ['kind' => 'import', 'file' => 'web/js/main.js', 'line' => 1, 'certain' => true, 'code' => "import './app';"],
        ], $files->loadersOf('web/js/app.js'));
        self::assertSame(['web/js/app.js'], array_column($files->loadersOf('web/js/dir/index.js'), 'file'));
        self::assertSame([], $files->loadersOf('web/js/gone.js'));
    }

    public function testAFileThatGitIgnoresIsNoLoader(): void
    {
        $this->write('.gitignore', "/public/build\n/dist\n*.cache.js\n");
        $this->write('src/app.css', '');
        foreach (['src/main.js', 'src/fresh.js', 'public/build/app-1.js', 'dist/own.js', 'dist/made.js', 'src/main.cache.js'] as $loader) {
            $this->write($loader, "import '" . str_repeat('../', substr_count($loader, '/')) . "src/app.css';");
        }
        $withoutGit = new LoadedFiles($this->root);
        self::assertCount(6, $withoutGit->loadersOf('src/app.css'));

        // A tracked file below an ignored folder, and a new one that nothing ignores, are files of the project.
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q && git add .gitignore src/main.js && git add -f dist/own.js', $output, $exit);
        self::assertSame(0, $exit);
        self::assertSame(['dist/own.js', 'src/fresh.js', 'src/main.js'], array_column((new LoadedFiles($this->root))->loadersOf('src/app.css'), 'file'));
        // The root can be a folder of the repository, and an ignored file itself can be asked for.
        $this->write('src/near.js', "import './app.css';");
        $this->write('src/near.cache.js', "import './app.css';");
        self::assertSame(['near.js'], array_column((new LoadedFiles($this->root . '/src'))->loadersOf('app.css'), 'file'));
        $this->write('src/page.html', '<script src="main.cache.js"></script>');
        self::assertSame(['src/page.html'], array_column((new LoadedFiles($this->root))->loadersOf('src/main.cache.js'), 'file'));
    }

    public function testFindsTheLoaderThroughALinkAndWithAnyCaseOfItsEnding(): void
    {
        $this->write('releases/1/app.js', '');
        symlink('releases/1', $this->root . '/current');
        $this->write('INDEX.HTML', '<script src="current/app.js"></script>');
        $files = new LoadedFiles($this->root);

        self::assertSame(['INDEX.HTML'], array_column($files->loadersOf('releases/1/app.js'), 'file'));
        self::assertSame(['INDEX.HTML'], array_column($files->loadersOf('current/app.js'), 'file'));
    }

    public function testFileLinksOfAPageNeedNoMap(): void
    {
        $this->write('index.html', '<script src="a.js"></script>');
        $this->write('a.js', "import './gone.js'");
        $inspector = new FileLinkInspector($this->root, null);

        $page = $inspector->inspect('index.html')->toArray();
        self::assertSame(['partial', 'loaded_files_only'], [$page['status'], $page['reason']]);
        self::assertSame([[
            'text' => 'a.js', 'line' => 1, 'column' => 14, 'kind' => 'script', 'certain' => true,
            'targets' => [['id' => 'file:a.js', 'file' => 'a.js', 'line' => 1]],
        ]], $page['links']);
        $script = $inspector->inspect('a.js')->toArray();
        self::assertSame([['text' => './gone.js', 'line' => 1, 'column' => 9, 'kind' => 'import', 'reason' => 'no_such_file']], $script['unresolved']);
        self::assertSame(['index.html'], array_column($script['loaded_by'] ?? [], 'file'));

        $this->write('page.php', "<?php function f(): void {} ?>\n<script src=\"a.js\"></script>");
        $php = $inspector->inspect('page.php')->toArray();
        self::assertSame(['no_map', null], [$php['reason'], $php['loaded_by']]);
        self::assertSame(['a.js'], array_column($php['links'], 'text'));
        self::assertSame(['f'], array_column($php['declarations'], 'name'));
    }

    public function testOneOddFileDoesNotEndTheAnswer(): void
    {
        $this->write('a.css', '');
        $this->write('long.css', 'x{content:"' . str_repeat('x', 200_000) . '"} @import "a.css";');
        $this->write('page.html', '<link rel="stylesheet" href="/x/' . str_repeat('a', 196) . 'é.css"><link rel="stylesheet" href="a.css">');
        $this->write('d&e.css', '');
        $this->write('named.html', '<link rel="stylesheet" href="d&amp;e.css">');
        $loaded = new LoadedFiles($this->root);

        self::assertSame(['long.css', 'page.html'], array_column($loaded->loadersOf('a.css'), 'file'));
        self::assertSame(['named.html'], array_column($loaded->loadersOf('d&e.css'), 'file'));
        $open = $loaded->of('page.html', (string) file_get_contents($this->root . '/page.html'))['unresolved'];
        self::assertTrue(mb_check_encoding($open[0]['text'], 'UTF-8'));
    }

    public function testKeepsOnlyTheTokensOfOneStatement(): void
    {
        $this->write('a.js', '');
        $bundle = str_repeat('f(a,b);x={y:1};', 20_000) . 'import "./a.js";';
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertCount(1, (new LoadedFiles($this->root))->of('bundle.js', $bundle)['found']);
        self::assertLessThan(20 * strlen($bundle), memory_get_peak_usage() - $before);
    }

    private function write(string $path, string $text): void
    {
        @mkdir(dirname($this->root . '/' . $path), 0o777, true);
        file_put_contents($this->root . '/' . $path, $text);
    }
}
