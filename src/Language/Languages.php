<?php

declare(strict_types=1);

namespace voku\AgentMap\Language;

use InvalidArgumentException;

/** Some languages, always in the same order. Two of them never claim the same file. */
final readonly class Languages
{
    /** @param non-empty-array<string, Language> $languages by name */
    private function __construct(private array $languages)
    {
    }

    /** All that agent-map knows by itself. A new one is a class that implements `Language`, and a line here. */
    public static function known(): self
    {
        return self::from([new PhpLanguage(), new TypeScriptLanguage(), new BloodLanguage()]);
    }

    /** @param list<string> $names */
    public static function named(array $names): self
    {
        $known = self::known()->languages;
        $supported = ' Supported: ' . implode(', ', array_keys($known)) . '.';
        $unknown = array_diff($names, array_keys($known));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown language: ' . implode(', ', $unknown) . '.' . $supported);
        }
        $chosen = array_intersect_key($known, array_flip($names));

        return $chosen === [] ? throw new InvalidArgumentException('At least one language is required.' . $supported) : new self($chosen);
    }

    /** The languages that the backend of a map names; PHP for a backend that names none, such as that of a very old map. */
    public static function ofBackend(string $backend): self
    {
        $parts = explode('+', $backend);
        $named = array_filter(self::known()->languages, static fn (Language $language): bool => in_array($language->backend(), $parts, true));

        return $named === [] ? self::php() : new self($named);
    }

    public static function php(): self
    {
        return self::from([new PhpLanguage()]);
    }

    /** @param non-empty-list<Language> $languages */
    public static function from(array $languages): self
    {
        $named = [];
        foreach ($languages as $language) {
            $named[$language->name()] = $language;
        }

        return new self($named);
    }

    /** @return non-empty-list<string> */
    public function names(): array
    {
        return array_keys($this->languages);
    }

    /** @return non-empty-list<Language> */
    public function all(): array
    {
        return array_values($this->languages);
    }

    /** @return non-empty-list<string> ends of file names */
    public function suffixes(): array
    {
        return array_merge(...array_map(static fn (Language $language): array => $language->suffixes(), $this->all()));
    }

    public function has(string $name): bool
    {
        return isset($this->languages[$name]);
    }

    public function isPhpOnly(): bool
    {
        return $this->names() === [PhpLanguage::NAME];
    }

    /** The language that reads the file, or null when none of these does. */
    public function ofPath(string $path): ?Language
    {
        foreach ($this->languages as $language) {
            foreach ($language->suffixes() as $suffix) {
                if (str_ends_with($path, $suffix)) {
                    return $language->reads($path) ? $language : null;
                }
            }
        }

        return null;
    }

    public function backend(): string
    {
        return implode('+', array_map(static fn (Language $language): string => $language->backend(), $this->all()));
    }

    /** The option that builds a map with these languages again, with a space before it; empty for PHP alone. */
    public function option(): string
    {
        return $this->isPhpOnly() ? '' : ' --languages=' . implode(',', $this->names());
    }
}
