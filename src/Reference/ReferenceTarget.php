<?php

declare(strict_types=1);

namespace voku\AgentMap\Reference;

/** The symbol whose references in documents, and for PHP in templates, are collected. */
final readonly class ReferenceTarget
{
    private function __construct(
        public string $classFqn,
        public ?string $member,
        public bool $onlyAsCode = false,
    ) {
    }

    public static function classLike(string $fqn): self
    {
        return new self(ltrim($fqn, '\\'), null);
    }

    public static function method(string $ownerFqn, string $name): self
    {
        return new self(ltrim($ownerFqn, '\\'), $name);
    }

    /** A function of a language that no template calls. Its name can be an ordinary word, so it counts only where it is marked as code. */
    public static function functionOfLanguage(string $name): self
    {
        return new self($name, null, true);
    }

    public function shortName(): string
    {
        $parts = explode('\\', $this->classFqn);

        return end($parts);
    }
}
