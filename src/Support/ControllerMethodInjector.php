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

    private function insertIntoClass(string $contents, string $insert): string
    {
        $tokens = token_get_all($contents);
        $classFound = false;
        $braceDepth = 0;
        $offset = 0;

        foreach ($tokens as $token) {
            $text = is_array($token) ? $token[1] : $token;

            if (! $classFound && is_array($token) && $token[0] === T_CLASS) {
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

    private function classUsesTrait(string $contents, string $trait): bool
    {
        $trait = ltrim($trait, '\\');
        $shortName = substr($trait, strrpos($trait, '\\') === false ? 0 : strrpos($trait, '\\') + 1);
        $alias = $shortName;

        if (preg_match('/^\s*use\s+'.preg_quote($trait, '/').'\s+as\s+([A-Za-z_][A-Za-z0-9_]*)\s*;/mi', $contents, $matches)) {
            $alias = $matches[1];
        }

        $classFound = false;
        $braceDepth = 0;
        $readingTraitUse = false;
        $traitStatement = '';

        foreach (token_get_all($contents) as $token) {
            $text = is_array($token) ? $token[1] : $token;

            if (! $classFound && is_array($token) && $token[0] === T_CLASS) {
                $classFound = true;

                continue;
            }

            if (! $classFound) {
                continue;
            }

            if ($braceDepth === 1 && is_array($token) && $token[0] === T_USE) {
                $readingTraitUse = true;
                $traitStatement = '';

                continue;
            }

            if ($readingTraitUse && ($text === ';' || $text === '{')) {
                $normalized = preg_replace('/\s+/', '', $traitStatement) ?? $traitStatement;

                foreach (explode(',', $normalized) as $usedTrait) {
                    $usedTrait = ltrim(explode('as', $usedTrait, 2)[0], '\\');

                    if (strcasecmp($usedTrait, $trait) === 0 || strcasecmp($usedTrait, $shortName) === 0 || strcasecmp($usedTrait, $alias) === 0) {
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
        }

        return false;
    }
}