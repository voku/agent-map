<?php

declare(strict_types=1);

namespace voku\AgentMap\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentMap\Cli\OutputFormatter;
use voku\AgentMap\Extract\BloodSymbolExtractor;
use voku\AgentMap\Index\MethodEntry;
use voku\AgentMap\Index\ParameterEntry;
use voku\AgentMap\Index\SymbolEntry;

final class ParameterSpellingTest extends TestCase
{
    public function testParametersArePrintedAsTheirLanguageWritesThem(): void
    {
        $parameters = [new ParameterEntry(name: 'input', nativeType: 'string'), new ParameterEntry(name: 'rest', variadic: true)];
        $payload = static fn (string $fqn): array => (new OutputFormatter())->symbolPayload(new SymbolEntry(
            kind: 'class',
            name: 'Matcher',
            fqn: $fqn,
            lineStart: 1,
            methods: [new MethodEntry(name: 'match', visibility: 'public', lineStart: 2, parameters: $parameters)],
            parameters: $parameters,
        ));

        $php = $payload('App\\Matcher');
        self::assertSame(['string $input', '...$rest'], $php['params']);
        self::assertSame($php['params'], $php['methods'][0]['params']);
        $typeScript = $payload('src/matcher.ts#Matcher');
        self::assertSame(['input: string', '...rest'], $typeScript['params']);
        self::assertSame($typeScript['params'], $typeScript['methods'][0]['params']);

        $blood = BloodSymbolExtractor::symbols('fn Field.insert(mut f: Field, text: str, move rest: Vec<u8>) { }', 'app/field.blood')[0];
        self::assertSame(['mut f: Field', 'text: str', 'move rest: Vec<u8>'], (new OutputFormatter())->symbolPayload($blood)['params']);
    }
}
