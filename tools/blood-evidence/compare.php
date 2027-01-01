<?php

declare(strict_types=1);

/**
 * Compares what BloodSymbolExtractor reads with what the Blood compiler says about the same sources.
 *
 * Usage, in a Blood package or workspace that `blood check` accepts:
 *   blood --json map --all --limit 1000000 'src/*.blood' 'pkg/**\/*.blood' > declarations.json
 *   php tools/blood-evidence/compare.php <workspace> declarations.json
 *
 * Compared are the names with their kinds per file, and for a function how many parameters it has and what it returns.
 * Exit code 1 when anything differs.
 */

use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Index\SymbolEntry;

require __DIR__ . '/../../vendor/autoload.php';

const KINDS = [
    'fn' => 'function', 'const' => 'constant', 'struct' => 'struct', 'enum' => 'enum', 'trait' => 'trait',
    'refined' => 'type_alias', 'type' => 'type_alias', 'service' => 'service', 'layer' => 'layer', 'bundle' => 'layer',
];

[, $root, $json] = $argv + [1 => '', 2 => ''];
$declarations = json_decode((string) file_get_contents($json), true, 512, JSON_THROW_ON_ERROR);
$expected = [];
foreach ($declarations as $declaration) {
    $expected[$declaration['file']] ??= [];
    if (isset(KINDS[$declaration['kind']])) {
        $expected[$declaration['file']][] = [KINDS[$declaration['kind']], $declaration['name'], $declaration['sig'] ?? ''];
    }
}

$started = microtime(true);
$same = 0;
$signatures = 0;
$different = [];
foreach ($expected as $file => $names) {
    $source = (string) file_get_contents($root . '/' . $file);
    try {
        $symbols = BloodSymbolExtractor::symbols($source, $file);
    } catch (RuntimeException $exception) {
        $different[] = $file . ': ' . $exception->getMessage();
        continue;
    }
    preg_match_all('~^namespace\s+([\w.#]+)~m', $source, $namespaces);
    $read = [];
    foreach ($symbols as $symbol) {
        $read[$symbol->kind . ' ' . str_replace('r#', '', $symbol->name)][] = $symbol;
    }
    foreach ($names as [$kind, $name, $signature]) {
        $found = null;
        // The last one is for a name that is written in full, as its namespace is another one of the package.
        foreach ([...$namespaces[1], ''] as $namespace) {
            $key = $kind . ' ' . ($namespace === '' ? $name : substr($name, strlen($namespace) + 1));
            if (($namespace === '' || str_starts_with($name, $namespace . '.')) && isset($read[$key])) {
                $found = array_shift($read[$key]);
                if ($read[$key] === []) {
                    unset($read[$key]);
                }
                break;
            }
        }
        if (!$found instanceof SymbolEntry) {
            $different[] = $file . ': not read: ' . $kind . ' ' . $name;
            continue;
        }
        ++$same;
        if ($kind === 'function' && signatureOf($found) !== compilerSignature($signature)) {
            $different[] = $file . ':' . $found->lineStart . ': read `' . signatureOf($found) . '`, the compiler says `' . compilerSignature($signature) . '`';
        } elseif ($kind === 'function') {
            ++$signatures;
        }
    }
    foreach ($read as $key => $left) {
        $different[] = $file . ':' . $left[0]->lineStart . ': not known to the compiler: ' . $key;
    }
}

printf("%d files, %d declarations found, %d signatures the same, %d differences, %.1f s\n", count($expected), $same, $signatures, count($different), microtime(true) - $started);
echo implode("\n", array_slice($different, 0, 40)), $different === [] ? '' : "\n";
exit($different === [] ? 0 : 1);

function signatureOf(SymbolEntry $symbol): string
{
    $parameters = array_map(static fn ($parameter): string => $parameter->name . ': ' . $parameter->nativeType, $symbol->parameters);

    return str_replace([' ', 'r#'], '', implode(', ', $parameters) . ' -> ' . $symbol->nativeReturnType);
}

/** The printed form, read by the same rules: `priv fn a.b(mut x: T) -> U needs { S }`. */
function compilerSignature(string $signature): string
{
    $symbols = BloodSymbolExtractor::symbols($signature . ' {}', '');

    return $symbols === [] ? 'unreadable: ' . $signature : signatureOf($symbols[0]);
}
