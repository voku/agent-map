<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentMap\IO\FilesystemPath;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\Temporal\GitCommandRunner;

/**
 * Which files of the project a page, a stylesheet or a script loads, and which of them load a given file.
 *
 * Everything is read from the current text, so no map is needed. A target is certain only when the text alone decides it:
 * a relative address of a script, a stylesheet or a plain page. An address from the root of the web server, and any
 * address in a template, leads to every file it can mean and is marked as uncertain. Nothing else is guessed.
 *
 * @phpstan-type Found array{kind: string, text: string, line: int, column: int, certain: bool, files: non-empty-list<string>}
 * @phpstan-type Unresolved array{text: string, line: int, column: int, kind: string, reason: string}
 * @phpstan-type Loader array{kind: string, file: string, line: int, certain: bool, code: string}
 */
final class LoadedFiles
{
    /** An expression stands where the address would. */
    public const DYNAMIC = 'dynamic';

    /** The address is clear and nothing is there, for example because a build writes the file. */
    public const NO_SUCH_FILE = 'no_such_file';

    /** Neither a path nor a package that a package.json above the file names, for example an alias of a bundler. */
    public const UNKNOWN_NAME = 'unknown_name';

    /** More files than a reader could choose from. */
    public const TOO_MANY_FILES = 'too_many_files';

    private const MAXIMUM_FILES = 10;

    private const CODE_LENGTH = 200;

    private const SCRIPT_ENDINGS = ['', '.ts', '.tsx', '.d.ts', '.mts', '.cts', '.js', '.jsx', '.mjs', '.cjs', '.json', '.vue', '.svelte', '.css', '.scss'];

    /** What a script names with the ending of the file that a compiler makes from it. */
    private const COMPILED = ['.js' => ['.ts', '.tsx'], '.jsx' => ['.tsx'], '.mjs' => ['.mts'], '.cjs' => ['.cts']];

    private const NODE_MODULES = ['assert', 'async_hooks', 'buffer', 'child_process', 'cluster', 'console', 'constants', 'crypto', 'dgram',
        'diagnostics_channel', 'dns', 'domain', 'events', 'fs', 'http', 'http2', 'https', 'inspector', 'module', 'net', 'os', 'path', 'perf_hooks',
        'process', 'punycode', 'querystring', 'readline', 'repl', 'stream', 'string_decoder', 'timers', 'tls', 'tty', 'url', 'util', 'v8', 'vm',
        'wasi', 'worker_threads', 'zlib'];

    private readonly string $root;

    private readonly LoadScanner $scanner;

    /** @var array<string, list<string>> by ending */
    private array $files = [];

    /** @var array<string, list<string>> by directory */
    private array $packages = [];

    /** @var array<string, bool> by directory */
    private array $checkouts = [];

    /** @var array<string, true>|null what Git ignores: files, and folders of which it ignores everything */
    private ?array $ignored = null;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false) {
            throw new InvalidArgumentException('The project root does not exist: ' . $root);
        }
        $this->root = rtrim(FilesystemPath::normalize($real), '/');
        $this->scanner = new LoadScanner();
    }

    /**
     * @param string $path relative to the root
     *
     * @return array{found: list<Found>, unresolved: list<Unresolved>, outside: int}
     */
    public function of(string $path, string $source): array
    {
        $result = ['found' => [], 'unresolved' => [], 'outside' => 0];
        $loads = $this->scanner->scan($path, $source);
        $moved = in_array(LoadScanner::BASE, array_column($loads, 'kind'), true);
        foreach ($loads as $load) {
            if ($load['kind'] === LoadScanner::BASE || stripos($load['text'], 'data:') === 0) {
                continue;
            }
            $before = substr($source, 0, $load['start']);
            $line = substr_count($before, "\n") + 1;
            $column = $load['start'] - (int) strrpos("\n" . $before, "\n") + 1;
            // An expression can go over lines and hold anything: its first line says where it is.
            $text = explode("\n", $load['text'], 2)[0];
            $place = ['text' => mb_check_encoding($text, 'UTF-8') ? mb_strcut(str_replace("\x01", '', $text), 0, self::CODE_LENGTH, 'UTF-8') : '', 'line' => $line, 'column' => $column];
            $target = $load['dynamic'] ? self::DYNAMIC : $this->resolve($path, $load['kind'], $load['text'], $moved);
            if (is_array($target)) {
                $result['found'][] = ['kind' => $load['kind'], ...$place, ...$target];
            } elseif ($target === 'outside') {
                ++$result['outside'];
            } elseif ($target !== null) {
                $result['unresolved'][] = [...$place, 'kind' => $load['kind'], 'reason' => $target];
            }
        }

        return $result;
    }

    /**
     * @param string $path relative to the root
     *
     * @return list<Loader> in the order of the paths; a file that loads it twice is listed once, one that Git ignores never
     */
    public function loadersOf(string $path): array
    {
        $loaders = [];
        // Most files do not even hold the name. `index` can be left out, and `_x.scss` is named without its underscore.
        $name = ltrim((string) preg_replace('~(?:\.d)?\.[^.]*$~', '', basename($path)), '_');
        $source = $this->read($path);
        // A loader can name the file through a link to it or to its directory.
        $real = realpath($this->root . '/' . $path);
        $endings = LoadScanner::extensions();
        foreach ($source === null ? [] : $this->filesWith([...$endings, ...array_map(strtoupper(...), $endings)]) as $file) {
            $text = $file === $path || $this->isIgnored($file) ? null : $this->read($file);
            if ($text === null || ($name !== 'index' && !self::names($text, $name))) {
                continue;
            }
            foreach ($this->of($file, $text)['found'] as $found) {
                if (in_array($real, array_map(fn (string $target): string|false => realpath($this->root . '/' . $target), $found['files']), true)) {
                    $code = substr(trim(explode("\n", $text)[$found['line'] - 1] ?? ''), 0, self::CODE_LENGTH);
                    $loaders[] = [
                        'kind' => $found['kind'],
                        'file' => $file,
                        'line' => $found['line'],
                        'certain' => $found['certain'],
                        'code' => mb_check_encoding($code, 'UTF-8') ? $code : mb_scrub($code, 'UTF-8'),
                    ];
                    break;
                }
            }
        }

        return $loaders;
    }

    /** Whether the name stands in the text, as it is or as a page or an address writes it. */
    private static function names(string $text, string $name): bool
    {
        return str_contains($text, $name)
            || (preg_match('~^[\w.-]+$~', $name) !== 1 && str_contains(rawurldecode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)), rawurldecode($name)));
    }

    /** @return array{certain: bool, files: non-empty-list<string>}|string|null the files, `outside`, a reason, or null for no address */
    private function resolve(string $path, string $kind, string $address, bool $moved): array|string|null
    {
        $language = LoadScanner::language($path);
        // The compiler of a component follows these as it follows an import, and leaves any other address as it is.
        $imports = $kind === 'import' || ($language === LoadScanner::COMPONENT && preg_match('~^[.@\~]~', $address) === 1);
        if (!$imports) {
            $markup = $language !== LoadScanner::CSS && $language !== LoadScanner::SCRIPT;
            $address = trim($markup ? html_entity_decode($address, ENT_QUOTES | ENT_HTML5) : $address);
        }
        if ($address === '' || ($address[0] === '#' && !$imports)) {
            return null;
        }
        if (str_starts_with($address, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $address) === 1) {
            return 'outside';
        }
        $address = (string) preg_replace($imports ? '~(?<!^)[?#].*~s' : '~[?#].*~s', '', $address);
        $address = $imports ? $address : rawurldecode($address);
        if ($address === '') {
            return null;
        }
        $served = match ($language) {
            LoadScanner::TEMPLATE, LoadScanner::PHP => true,
            LoadScanner::HTML => $moved,
            LoadScanner::COMPONENT => $kind !== 'stylesheet',
            default => false,
        };
        if ($imports && preg_match('~^(?:/|\.\.?(?:/|$))~', $address) !== 1) {
            return $this->isPackage($path, $address) ? 'outside' : self::UNKNOWN_NAME;
        }
        if ($address[0] === '/' || ($served && $language !== LoadScanner::COMPONENT) || ($served && !$imports)) {
            return $this->served($address);
        }

        $target = self::normalize(dirname($path) . '/' . $address);
        if ($target === null) {
            return 'outside';
        }
        $files = [];
        $outside = false;
        $stylesheet = $kind === 'stylesheet' && in_array($language, [LoadScanner::CSS, LoadScanner::COMPONENT], true);
        foreach ($this->candidates($target, $imports, $stylesheet, str_ends_with(strtolower($path), '.css')) as $candidate) {
            if ($this->read($candidate, false) === null) {
                $outside = $outside || is_file($this->root . '/' . $candidate);
                continue;
            }
            $files[] = $candidate;
            if ($candidate === $target) {
                break;
            }
        }
        if ($files !== []) {
            // `./x` with an x.ts and an x.js beside it: the bundler decides. An image in a .scss file is looked up from the
            // stylesheet that is made of it, which can stand elsewhere.
            $compiled = $kind === 'asset' && $language === LoadScanner::CSS && !str_ends_with(strtolower($path), '.css');

            return ['certain' => count($files) === 1 && !$compiled, 'files' => $files];
        }
        $package = $stylesheet && $this->isPackage($path, ltrim($address, '~'));

        return $outside || $package ? 'outside' : self::NO_SUCH_FILE;
    }

    /** @return list<string> */
    private function candidates(string $target, bool $import, bool $stylesheet, bool $plain): array
    {
        if ($stylesheet && $plain) {
            // The browser takes the address as it is, a bundler adds the ending.
            return [$target, $target . '.css'];
        }
        if ($stylesheet) {
            $partial = (dirname($target) === '.' ? '' : dirname($target) . '/') . '_' . basename($target);

            return [$target, $target . '.scss', $partial . '.scss', $partial, $target . '.less', $target . '.css', $target . '/_index.scss', $target . '/index.scss'];
        }
        if (!$import) {
            return [$target];
        }
        $candidates = array_map(static fn (string $ending): string => $target . $ending, self::SCRIPT_ENDINGS);
        foreach (self::COMPILED as $ending => $sources) {
            if (str_ends_with($target, $ending)) {
                foreach ($sources as $source) {
                    $candidates[] = substr($target, 0, -strlen($ending)) . $source;
                }
            }
        }
        // A directory stands for its index, but only where no file has the name.
        foreach ($candidates as $candidate) {
            if (is_file($this->root . '/' . $candidate)) {
                return $candidates;
            }
        }

        return array_map(static fn (string $ending): string => ltrim($target . '/index' . $ending, '/'), array_slice(self::SCRIPT_ENDINGS, 1));
    }

    /** @return array{certain: bool, files: non-empty-list<string>}|string */
    private function served(string $address): array|string
    {
        $path = self::normalize(preg_replace('~^(?:\.{0,2}/)+~', '', $address) ?? '') ?? '';
        $ending = strrchr(basename($path), '.');
        if ($path === '' || $ending === false) {
            return self::NO_SUCH_FILE;
        }
        $files = array_values(array_filter(
            $this->filesWith([$ending]),
            static fn (string $file): bool => $file === $path || str_ends_with($file, '/' . $path),
        ));

        return match (true) {
            $files === [] => self::NO_SUCH_FILE,
            count($files) > self::MAXIMUM_FILES => self::TOO_MANY_FILES,
            default => ['certain' => false, 'files' => $files],
        };
    }

    /** Whether Node has the module, or a package.json from the directory of the file up to the root names the package. */
    private function isPackage(string $path, string $name): bool
    {
        $parts = explode('/', $name);
        if (in_array($parts[0], self::NODE_MODULES, true)) {
            return true;
        }
        $package = str_starts_with($name, '@') ? implode('/', array_slice($parts, 0, 2)) : $parts[0];
        $directory = $path;
        do {
            $directory = dirname($directory);
            if (!isset($this->packages[$directory])) {
                $text = $this->read(($directory === '.' ? '' : $directory . '/') . 'package.json');
                $manifest = $text === null ? null : json_decode($text, true);
                // A package can import itself by its name.
                $names = is_array($manifest) && is_string($manifest['name'] ?? null) ? [$manifest['name']] : [];
                foreach (['dependencies', 'devDependencies', 'peerDependencies', 'optionalDependencies'] as $section) {
                    $entries = is_array($manifest) ? $manifest[$section] ?? null : null;
                    array_push($names, ...array_map(strval(...), array_keys(is_array($entries) ? $entries : [])));
                }
                $this->packages[$directory] = $names;
            }
            // The types of a package without its own are a package too.
            if (in_array($package, $this->packages[$directory], true) || in_array('@types/' . $package, $this->packages[$directory], true)) {
                return true;
            }
        } while ($directory !== '.');

        return false;
    }

    /**
     * @param list<string> $endings
     *
     * @return list<string>
     */
    private function filesWith(array $endings): array
    {
        return $this->files[implode('|', $endings)] ??= array_values(array_filter(
            // Named, because the finder leaves out the scripts of these two for a map. A page loads them all the same.
            (new PhpFileFinder($endings))->find($this->root, ['.', 'build', 'dist']),
            fn (string $file): bool => !$this->isOtherCheckout(dirname($file)),
        ));
    }

    /** A worktree or a repository inside the project has files of the same names, which belong to another state of it. */
    private function isOtherCheckout(string $directory): bool
    {
        return $directory !== '.'
            && ($this->checkouts[$directory] ??= file_exists($this->root . '/' . $directory . '/.git') || $this->isOtherCheckout(dirname($directory)));
    }

    /** A file that Git ignores is made from others or belongs to one machine. Without Git nothing is ignored. */
    private function isIgnored(string $file): bool
    {
        if ($this->ignored === null) {
            try {
                $list = (new GitCommandRunner())->run($this->root, ['-c', 'core.fsmonitor=false', 'ls-files', '--others', '--ignored', '--exclude-standard', '--directory', '-z']);
            } catch (RuntimeException) {
                $list = '';
            }
            $this->ignored = array_fill_keys(array_map(static fn (string $name): string => rtrim($name, '/'), explode("\0", $list)), true);
        }
        for ($part = $file; $part !== '.'; $part = dirname($part)) {
            if (isset($this->ignored[$part])) {
                return true;
            }
        }

        return false;
    }

    /** The text of a file of the project, null for one that is not there, a link that leaves the project, or a library. */
    private function read(string $path, bool $text = true): ?string
    {
        $real = realpath($this->root . '/' . $path);
        if ($real === false || !is_file($real) || !FilesystemPath::isWithin($this->root, FilesystemPath::normalize($real))
            || preg_match('~(?:^|/)(?:vendor|node_modules)/~', $path) === 1) {
            return null;
        }
        $source = $text ? @file_get_contents($real) : '';

        return $source === false ? null : $source;
    }

    /** Null for a path that leaves the project. */
    private static function normalize(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if (array_pop($parts) === null) {
                    return null;
                }
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
