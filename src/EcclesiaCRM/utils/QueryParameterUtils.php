<?php

namespace EcclesiaCRM\Utils;

use InvalidArgumentException;

class QueryParameterUtils
{
    /**
     * Compile legacy ~alias~ placeholders into bound values. SQL fragments must
     * already have been validated against an authoritative allowlist.
     */
    public static function compile(string $sql, array $values, array $fragments = []): array
    {
        $bindings = [];
        $pattern = '/\'(?:\\\\.|\'\'|[^\'\\\\])*\'|"(?:\\\\.|""|[^"\\\\])*"|`(?:``|[^`])*`|--[^\r\n]*|#[^\r\n]*|\/\*.*?\*\/|~[A-Za-z0-9_]+~/s';
        $compiled = preg_replace_callback($pattern, static function ($match) use ($values, $fragments, &$bindings) {
            $part = $match[0];
            if ($part[0] === '-' || $part[0] === '#' || str_starts_with($part, '/*')) {
                return $part;
            }

            if ($part[0] === '~') {
                $alias = substr($part, 1, -1);
                if (!array_key_exists($alias, $values)) {
                    throw new InvalidArgumentException('Missing query parameter.');
                }
                if (array_key_exists($alias, $fragments)) {
                    return $fragments[$alias];
                }
                $bindings[] = $values[$alias];
                return '?';
            }

            if (!preg_match('/~[A-Za-z0-9_]+~/', $part)) {
                return $part;
            }
            if ($part[0] === '`' || str_contains($part, '\\')) {
                throw new InvalidArgumentException('Unsupported query parameter context.');
            }

            $quote = $part[0];
            $pieces = preg_split('/(~[A-Za-z0-9_]+~)/', substr($part, 1, -1), -1, PREG_SPLIT_DELIM_CAPTURE);
            $expression = [];
            foreach ($pieces as $piece) {
                if (preg_match('/\A~([A-Za-z0-9_]+)~\z/', $piece, $placeholder)) {
                    $alias = $placeholder[1];
                    if (!array_key_exists($alias, $values) || array_key_exists($alias, $fragments)) {
                        throw new InvalidArgumentException('Invalid query parameter context.');
                    }
                    $bindings[] = $values[$alias];
                    $expression[] = '?';
                } elseif ($piece !== '') {
                    $expression[] = $quote . $piece . $quote;
                }
            }

            return count($expression) === 1 ? $expression[0] : 'CONCAT(' . implode(', ', $expression) . ')';
        }, $sql);

        if ($compiled === null) {
            throw new InvalidArgumentException('Unable to process query parameters.');
        }

        return [$compiled, $bindings];
    }
}
