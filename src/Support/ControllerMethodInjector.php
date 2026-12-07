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
        return $this->insertIntoClass($contents, $methods);
    }

    public function injectTrait(string $contents, string $trait): string
    {
        if (str_contains($contents, 'use '.$trait.';')) {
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
}