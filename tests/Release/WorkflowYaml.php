<?php

namespace Langsys\SDK\Tests\Release;

/**
 * A reader for the YAML this repository's workflows use: block mappings and
 * sequences, `|` and `>` block scalars, quoted and plain scalars and flow
 * sequences. Values stay strings. A line it cannot read throws.
 */
final class WorkflowYaml
{
    public static function read(string $yaml): array
    {
        $lines = explode("\n", str_replace("\r", '', $yaml));
        $i = 0;
        $first = self::nextLine($lines, 0);

        return self::yamlBlock($lines, $i, $first === null ? 0 : self::indentOf($lines[$first]));
    }

    private static function nextLine(array $lines, int $i): ?int
    {
        for ($n = count($lines); $i < $n; $i++) {
            $text = ltrim($lines[$i]);
            if ($text !== '' && $text[0] !== '#') {
                return $i;
            }
        }

        return null;
    }

    private static function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    private static function yamlBlock(array &$lines, int &$i, int $indent): array
    {
        $first = self::nextLine($lines, $i);
        $sequence = $first !== null && preg_match('/^- |^-$/', ltrim($lines[$first]));
        $out = [];

        while (($j = self::nextLine($lines, $i)) !== null && self::indentOf($lines[$j]) === $indent) {
            $text = substr($lines[$j], $indent);

            if ($sequence) {
                if (!preg_match('/^- ?(.*)$/', $text, $m)) {
                    break;
                }
                if (preg_match('/^[^\'"\[{\s][^:]*:( |$)/', $m[1])) {
                    $lines[$j] = str_repeat(' ', $indent + 2) . $m[1];
                    $i = $j;
                    $out[] = self::yamlBlock($lines, $i, $indent + 2);
                } else {
                    $i = $j + 1;
                    $out[] = self::yamlScalar($m[1]);
                }
                continue;
            }

            if (!preg_match('/^([^:\s][^:]*):(?:\s+(.*))?$/', $text, $m)) {
                throw new \RuntimeException('A line this reader cannot read: ' . $lines[$j]);
            }
            $key = trim($m[1], '\'"');
            $rest = isset($m[2]) ? trim($m[2]) : '';
            $i = $j + 1;

            if ($rest === '') {
                $k = self::nextLine($lines, $i);
                $child = $k === null ? -1 : self::indentOf($lines[$k]);
                $listHere = $k !== null && $child === $indent && preg_match('/^- /', ltrim($lines[$k]));
                $out[$key] = $child > $indent || $listHere ? self::yamlBlock($lines, $i, $child) : null;
            } elseif (preg_match('/^[|>][-+]?$/', $rest)) {
                $body = [];
                for ($n = count($lines); $i < $n && (trim($lines[$i]) === '' || self::indentOf($lines[$i]) > $indent); $i++) {
                    $body[] = $lines[$i];
                }
                while ($body && trim(end($body)) === '') {
                    array_pop($body);
                }
                $cut = min(array_map(function ($line) {
                    return trim($line) === '' ? PHP_INT_MAX : self::indentOf($line);
                }, $body ?: ['']));
                $out[$key] = implode("\n", array_map(function ($line) use ($cut) {
                    return (string) substr($line, $cut);
                }, $body));
            } else {
                $out[$key] = self::yamlScalar($rest);
            }
        }

        return $out;
    }

    /** @return string|array|null */
    private static function yamlScalar(string $text)
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if ($text[0] === "'") {
            return str_replace("''", "'", substr($text, 1, strrpos($text, "'") - 1));
        }
        if ($text[0] === '"') {
            return json_decode(substr($text, 0, strrpos($text, '"') + 1));
        }
        if ($text[0] === '[') {
            $items = array_filter(array_map('trim', explode(',', substr($text, 1, strrpos($text, ']') - 1))), 'strlen');

            return array_values(array_map([self::class, 'yamlScalar'], $items));
        }

        return trim(preg_replace('/\s+#.*$/', '', $text));
    }
}
