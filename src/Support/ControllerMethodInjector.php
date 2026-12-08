<?php

namespace Arbp\LaravelApiGenerator\Support;

use RuntimeException;

class ControllerMethodInjector
{
    public function className(string $contents): ?string
    {
        $namespace = '';

        if (preg_match('/^\s*namespace\s+([^;]+);/m', $contents, $matches)) {
            $namespace = trim($matches[1]).'\\';
        }

        if (! preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $contents, $matches)) {
            return null;
        }

        return $namespace.$matches[1];
    }

    public function injectMethods(string $contents, string $methods): string
    {
        $existingMethods = $this->methodNames($contents);
        preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $methods, $matches);

        foreach ($matches[1] as $method) {
            if (in_array(strtolower($method), $existingMethods, true)) {
                throw new RuntimeException("Method controller {$method} sudah tersedia; tidak ada perubahan yang ditulis.");
            }
        }

        return $this->insertIntoClass($contents, $methods);
    }

    public function injectTrait(string $contents, string $trait): string
    {
        if ($this->classUsesTrait($contents, $trait)) {
            return $contents;
        }

        return $this->insertIntoClass($contents, "    use {$trait};");
    }

    public function injectImportedTrait(string $contents, string $trait): string
    {
        $trait = ltrim($trait, '\\');
        $shortName = substr($trait, strrpos($trait, '\\') === false ? 0 : strrpos($trait, '\\') + 1);
        $classOffset = $this->classDeclarationOffset($contents);
        $imports = $this->importsBeforeClass(substr($contents, 0, $classOffset));
        $alias = null;

        foreach ($imports as $import) {
            if (strcasecmp($import['class'], $trait) === 0) {
                $alias = $import['alias'];

                break;
            }
        }

        if ($alias === null) {
            $alias = $shortName;

            if (isset($imports[strtolower($alias)]) && strcasecmp($imports[strtolower($alias)]['class'], $trait) !== 0) {
                $alias = 'Sanctum'.$shortName;
                $suffix = 2;

                while (isset($imports[strtolower($alias)])) {
                    $alias = 'Sanctum'.$shortName.$suffix++;
                }
            }

            $import = 'use '.$trait.($alias === $shortName ? '' : ' as '.$alias).';';
            $contents = $this->insertClassImport($contents, $import);
        }

        if ($this->classUsesTrait($contents, $trait, $alias)) {
            return $contents;
        }

        return $this->insertIntoClass($contents, "    use {$alias};");
    }

    private function insertIntoClass(string $contents, string $insert): string
    {
        $tokens = token_get_all($contents, TOKEN_PARSE);
        $classOffset = $this->classDeclarationOffset($contents);
        $classFound = false;
        $braceDepth = 0;
        $offset = 0;

        foreach ($tokens as $token) {
            $text = is_array($token) ? $token[1] : $token;

            if (! $classFound && $offset === $classOffset && is_array($token) && $token[0] === T_CLASS) {
                $classFound = true;
            } elseif ($classFound && $text === '{') {
                $braceDepth++;
            } elseif ($classFound && $text === '}') {
                $braceDepth--;

                if ($braceDepth === 0) {
                    return substr($contents, 0, $offset)."\n{$insert}\n".substr($contents, $offset);
                }
            }

            $offset += strlen($text);
        }

        throw new RuntimeException('Tidak dapat menemukan batas class controller untuk menyisipkan kode.');
    }

    private function classDeclarationOffset(string $contents): int
    {
        $tokens = token_get_all($contents, TOKEN_PARSE);
        $offset = 0;

        foreach ($tokens as $index => $token) {
            $text = is_array($token) ? $token[1] : $token;

            if (is_array($token) && $token[0] === T_CLASS) {
                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    $nextToken = $tokens[$next];

                    if (is_array($nextToken) && in_array($nextToken[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }

                    if (is_array($nextToken) && $nextToken[0] === T_STRING) {
                        return $offset;
                    }

                    break;
                }
            }

            $offset += strlen($text);
        }

        throw new RuntimeException('Tidak dapat menemukan deklarasi class model untuk menambahkan trait.');
    }

    /** @return array<string, array{class: string, alias: string}> */
    private function importsBeforeClass(string $contents): array
    {
        preg_match_all('/^\h*use\h+([^;]+);/mi', $contents, $matches);
        $imports = [];

        foreach ($matches[1] as $statement) {
            $statement = trim($statement);

            if (preg_match('/^(?:function|const)\s+/i', $statement)) {
                continue;
            }

            if (preg_match('/^(.+)\\\{(.+)\}$/', $statement, $groupMatch)) {
                $prefix = trim($groupMatch[1], " \\\t\n\r\0\x0B").'\\';
                $entries = explode(',', $groupMatch[2]);
            } else {
                $prefix = '';
                $entries = explode(',', $statement);
            }

            foreach ($entries as $entry) {
                $entry = trim($entry);

                if (! preg_match('/^(.+?)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?$/i', $entry, $importMatch)) {
                    continue;
                }

                $class = ltrim($prefix.$importMatch[1], '\\');
                $alias = $importMatch[2] ?? substr($class, strrpos($class, '\\') === false ? 0 : strrpos($class, '\\') + 1);
                $imports[strtolower($alias)] = ['class' => $class, 'alias' => $alias];
            }
        }

        return $imports;
    }

    private function insertClassImport(string $contents, string $import): string
    {
        $classOffset = $this->classDeclarationOffset($contents);
        $prefix = substr($contents, 0, $classOffset);
        $lineEnding = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        preg_match_all('/^[ \t]*use[ \t]+[^;]+;/m', $prefix, $matches, PREG_OFFSET_CAPTURE);

        if ($matches[0] !== []) {
            [$statement, $statementOffset] = end($matches[0]);
            $offset = $this->lineEndOffset($contents, $statementOffset + strlen($statement));

            return substr($contents, 0, $offset).$import.$lineEnding.substr($contents, $offset);
        }

        if (preg_match_all('/^[ \t]*namespace[ \t]+[^;{]+[;{]/m', $prefix, $namespaces, PREG_OFFSET_CAPTURE) && $namespaces[0] !== []) {
            [$namespace, $namespaceOffset] = end($namespaces[0]);
            $offset = $this->lineEndOffset($contents, $namespaceOffset + strlen($namespace));

            return substr($contents, 0, $offset).$import.$lineEnding.substr($contents, $offset);
        }

        if (preg_match('/^[ \t]*declare[ \t]*\([^;]+\);/m', $prefix, $declare, PREG_OFFSET_CAPTURE)) {
            $offset = $this->lineEndOffset($contents, $declare[0][1] + strlen($declare[0][0]));

            return substr($contents, 0, $offset).$import.$lineEnding.substr($contents, $offset);
        }

        $openTagEnd = strpos($contents, '<?php');

        if ($openTagEnd === false) {
            throw new RuntimeException('Tidak dapat menemukan bagian import pada file model.');
        }

        $offset = $openTagEnd + strlen('<?php');

        return substr($contents, 0, $offset).$lineEnding.$import.$lineEnding.substr($contents, $offset);
    }

    private function lineEndOffset(string $contents, int $offset): int
    {
        $lineEnd = strpos($contents, "\n", $offset);

        return $lineEnd === false ? strlen($contents) : $lineEnd + 1;
    }

    /** @return array<int, string> */
    private function methodNames(string $contents): array
    {
        $names = [];
        $expectName = false;

        foreach (token_get_all($contents) as $token) {
            if (! is_array($token)) {
                if ($expectName && trim($token) !== '&') {
                    $expectName = false;
                }

                continue;
            }

            if ($token[0] === T_FUNCTION) {
                $expectName = true;

                continue;
            }

            if (! $expectName || in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if ($token[0] === T_STRING) {
                $names[] = strtolower($token[1]);
            }

            $expectName = false;
        }

        return $names;
    }

    private function classUsesTrait(string $contents, string $trait, ?string $alias = null): bool
    {
        $trait = ltrim($trait, '\\');
        $shortName = substr($trait, strrpos($trait, '\\') === false ? 0 : strrpos($trait, '\\') + 1);
        $alias ??= $shortName;
        $classOffset = $this->classDeclarationOffset($contents);
        $imports = $this->importsBeforeClass(substr($contents, 0, $classOffset));
        $classFound = false;
        $braceDepth = 0;
        $readingTraitUse = false;
        $traitStatement = '';
        $offset = 0;

        foreach (token_get_all($contents, TOKEN_PARSE) as $token) {
            $text = is_array($token) ? $token[1] : $token;

            if (! $classFound && $offset === $classOffset && is_array($token) && $token[0] === T_CLASS) {
                $classFound = true;

                $offset += strlen($text);

                continue;
            }

            if (! $classFound) {
                $offset += strlen($text);

                continue;
            }

            if ($braceDepth === 1 && is_array($token) && $token[0] === T_USE) {
                $readingTraitUse = true;
                $traitStatement = '';

                continue;
            }

            if ($readingTraitUse && ($text === ';' || $text === '{')) {
                $normalized = preg_replace('/\s*,\s*/', ',', trim($traitStatement)) ?? trim($traitStatement);

                foreach (explode(',', $normalized) as $usedTrait) {
                    $usedTrait = preg_split('/\s+as\s+/i', trim($usedTrait), 2)[0];
                    $usedTrait = ltrim(preg_replace('/\s+/', '', $usedTrait) ?? $usedTrait, '\\');
                    $usedAlias = substr($usedTrait, strrpos($usedTrait, '\\') === false ? 0 : strrpos($usedTrait, '\\') + 1);
                    $resolvedTrait = str_contains($usedTrait, '\\')
                        ? $usedTrait
                        : ($imports[strtolower($usedTrait)]['class'] ?? null);

                    if (strcasecmp($usedTrait, $trait) === 0
                        || ($resolvedTrait !== null && strcasecmp($resolvedTrait, $trait) === 0)
                        || strcasecmp($usedAlias, $alias) === 0
                        || ($alias === $shortName && strcasecmp($usedAlias, $shortName) === 0 && $resolvedTrait === null)) {
                        return true;
                    }
                }

                $readingTraitUse = false;
            } elseif ($readingTraitUse) {
                $traitStatement .= $text;
            }

            if ($text === '{') {
                $braceDepth++;
            } elseif ($text === '}') {
                $braceDepth--;

                if ($braceDepth === 0) {
                    break;
                }
            }

            $offset += strlen($text);
        }

        return false;
    }
}