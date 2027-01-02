<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use RuntimeException;
use voku\AgentMap\Extract\LanguageTool;
use voku\AgentMap\Extract\NodeScript;
use voku\AgentMap\Extract\SymbolExtractor;
use voku\AgentMap\Extract\ToolProcess;
use voku\AgentMap\Extract\TypeScriptSymbolExtractor;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\Declaration;

/** TypeScript and JavaScript: the compiler reads both. */
final readonly class TypeScriptLanguage implements Language, FindsCallers, FindsDeclarations, RenamesFunctions
{
    public const string NAME = 'typescript';

    /** @param ?string $compiler directory of the `typescript` package, for a project that has none in its `node_modules` */
    public function __construct(private ?string $compiler = null)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function backend(): string
    {
        return 'typescript-compiler';
    }

    public function suffixes(): array
    {
        return ['.ts', '.tsx', '.mts', '.cts', '.js', '.jsx', '.mjs', '.cjs'];
    }

    /** `.d.ts`, `.d.mts` and `.d.cts` describe code that is somewhere else. */
    public function reads(string $path): bool
    {
        return preg_match('~\.d\.[cm]?ts$~', $path) !== 1;
    }

    /** `dist` and `build` in the root hold compiled output by convention. */
    public function isGenerated(string $relativePath): bool
    {
        return preg_match('~^(?:dist|build)/~', $relativePath) === 1;
    }

    public function extractor(): SymbolExtractor
    {
        return new TypeScriptSymbolExtractor(typeScriptPath: $this->compiler);
    }

    /** What a class extends also depends on the files that its imports lead to. */
    public function isCacheable(): bool
    {
        return false;
    }

    public function missing(string $root): ?string
    {
        return match (true) {
            ToolProcess::find('node') === null => 'Node.js on PATH',
            !is_file($this->compilerOf($root) . '/package.json') => 'the `typescript` npm package in node_modules, or AGENT_MAP_TYPESCRIPT_PATH',
            default => null,
        };
    }

    public function declarationsIn(string $source): DeclarationLines
    {
        return new ScriptDeclarations($source);
    }

    public function callersOf(AgentMapIndex $index, Declaration $declaration): CallEdges
    {
        $uses = $this->tool($index)->callers($declaration->file->path, $declaration->name());

        return CallEdges::usedAt($index, $declaration, $this->name(), $uses);
    }

    public function isFunctionName(string $name): bool
    {
        return preg_match('/\A[\p{L}\p{Nl}_$][\p{L}\p{Nl}\p{Mn}\p{Mc}\p{Nd}\p{Pc}$]*\z/u', $name) === 1;
    }

    public function renameFunction(AgentMapIndex $index, Declaration $function, string $newName): FunctionRename
    {
        $by = 'typescript_language_service';
        try {
            $answer = $this->tool($index)->rename($function->file->path, $function->symbol->name, $newName);
        } catch (RuntimeException $exception) {
            return FunctionRename::refused($by, [$exception->getMessage()]);
        }

        return $answer['problems'] === [] ? FunctionRename::of($by, $answer['places'], $answer['unclear']) : FunctionRename::refused($by, $answer['problems']);
    }

    public function isSameName(string $one, string $other): bool
    {
        return $one === $other;
    }

    public function mentions(string $source, string $name): array
    {
        return ScriptDeclarations::mentions($source, $name);
    }

    private function tool(AgentMapIndex $index): LanguageTool
    {
        $mine = Languages::from([$this]);
        $files = array_values(array_filter(array_column($index->files, 'path'), static fn (string $path): bool => $mine->ofPath($path) !== null));

        return new LanguageTool(
            'TypeScript',
            ['root' => $index->root, 'files' => $files, 'compiler' => $this->compilerOf($index->root)],
            static fn (string $do, string $input, int $seconds): ToolProcess => NodeScript::run(
                $do === 'callers' ? 'find-callers.mjs' : 'rename-function.mjs',
                $input,
                $seconds,
                ToolProcess::find('node') ?? throw new RuntimeException('Node.js is needed for this and was not found.'),
            ),
        );
    }

    /** A compiler that somebody chose is the only one that is asked. */
    private function compilerOf(string $root): string
    {
        $explicit = $this->compiler ?? getenv(TypeScriptSymbolExtractor::TYPESCRIPT_PATH_ENV);

        return is_string($explicit) && $explicit !== '' ? $explicit : rtrim($root, '/') . '/node_modules/typescript';
    }
}
