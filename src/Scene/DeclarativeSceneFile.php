<?php

declare(strict_types=1);

namespace PHPolygon\Editor\Scene;

use PhpToken;

/**
 * Whether a PHP scene file holds nothing but what the scene format can write
 * back: a Scene subclass whose methods return literals and declare entities.
 *
 * The editor regenerates a PHP scene from the objects its build() produced, so
 * loops, conditions, helpers, constants and comments would be replaced by their
 * result. Such a file is opened read-only. The check is deliberately strict:
 * refusing a harmless file costs a save, accepting a hand-written one destroys
 * it.
 */
final class DeclarativeSceneFile
{
    private const SCENE_METHODS = ['getName', 'getConfig', 'getSystems', 'build'];

    private const CALLS = ['entity', 'prefabInstance', 'with', 'child', 'end', 'persist', 'tag', 'at', 'rotated', 'scaled', 'withAuthored'];

    private const FORBIDDEN = [
        T_IF, T_ELSE, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_DO, T_SWITCH, T_MATCH, T_TRY, T_THROW,
        T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL, T_FN, T_CONST, T_GLOBAL, T_ISSET,
        T_EMPTY, T_ECHO, T_PRINT, T_LIST, T_YIELD, T_TRAIT, T_INTERFACE, T_ENUM, T_ABSTRACT, T_FINAL,
        T_ATTRIBUTE, T_CLONE, T_INSTANCEOF, T_COALESCE, T_BOOLEAN_AND, T_BOOLEAN_OR, T_ELLIPSIS,
        T_START_HEREDOC, T_INLINE_HTML, T_CLOSE_TAG, T_EXIT, T_UNSET, T_PRIVATE, T_PROTECTED,
        T_IMPLEMENTS, T_NULLSAFE_OBJECT_OPERATOR, T_PLUS_EQUAL, T_MINUS_EQUAL, T_CONCAT_EQUAL,
        T_INC, T_DEC, T_POW, T_SL, T_SR, T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL,
    ];

    /** Why rewriting the file would lose something, or null when it would not. */
    public static function handWritten(string $source): ?string
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_OPEN_TAG]),
        ));

        $uses = [];
        $classes = 0;
        $depth = 0;
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $at = " (line {$token->line})";

            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                return 'it has comments, which a save would remove'.$at;
            }
            if ($token->is(self::FORBIDDEN)) {
                return "it is hand-written code: `{$token->text}`".$at;
            }
            if ($token->is(['+', '*', '/', '%', '.', '?', '<', '>', '!', '&', '|', '^', '~', '@', '`', '"'])) {
                return "it computes values: `{$token->text}`".$at;
            }
            if ($token->is('-') && ! ($next?->is([T_LNUMBER, T_DNUMBER, T_STRING]) && $previous?->is(['(', ',', ':', '[', '=', T_DOUBLE_ARROW, T_RETURN]))) {
                return 'it computes values: `-`'.$at;
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            } elseif ($token->is(T_USE)) {
                if ($depth > 0 || ! $next?->is([T_STRING, T_NAME_QUALIFIED])) {
                    return 'it uses a trait, closure or function import'.$at;
                }
                $alias = ($tokens[$i + 2] ?? null)?->is(T_AS) ? $tokens[$i + 3]->text : null;
                $name = $next->text;
                $slash = strrpos($name, '\\');
                $uses[$alias ?? ($slash === false ? $name : substr($name, $slash + 1))] = $name;
            } elseif ($token->is(T_CLASS) && ! $previous?->is(T_DOUBLE_COLON)) {
                if (++$classes > 1 || ! ($tokens[$i + 2] ?? null)?->is(T_EXTENDS) || ($tokens[$i + 3] ?? null)?->text !== 'Scene') {
                    return 'it is more than a single class extending Scene'.$at;
                }
            } elseif ($token->is(T_STATIC)) {
                if (! $next?->is(T_FUNCTION)) {
                    return 'it uses `static`'.$at;
                }
            } elseif ($token->is(T_FUNCTION)) {
                $closure = $previous?->is(T_STATIC) && $next?->is('(');
                if (! $closure && ! ($previous?->is(T_PUBLIC) && in_array($next?->text, self::SCENE_METHODS, true))) {
                    return 'it has functions of its own'.$at;
                }
            } elseif ($token->is(T_VARIABLE)) {
                if (! in_array($token->text, ['$builder', '$c'], true)) {
                    return "it uses variables: `{$token->text}`".$at;
                }
            } elseif ($token->is(T_OBJECT_OPERATOR)) {
                $after = $tokens[$i + 2] ?? null;
                $call = $after?->is('(') && in_array($next?->text, self::CALLS, true);
                $assignment = $after?->is('=') && $previous?->text === '$c';
                if (! $call && ! $assignment) {
                    return "it calls `->{$next?->text}`, which a save cannot write".$at;
                }
            } elseif ($token->is(T_DOUBLE_COLON)) {
                $class = (string) $previous?->text;
                $class = $uses[$class] ?? ltrim($class, '\\');
                if (! $next?->is(T_CLASS) && ($tokens[$i + 2] ?? null)?->is('(') !== false) {
                    return 'it calls static methods'.$at;
                }
                if (! $next?->is(T_CLASS) && ! (enum_exists($class) && defined("{$class}::{$next?->text}"))) {
                    return "it uses a constant: `{$previous?->text}::{$next?->text}`".$at;
                }
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                if ($next?->is('(') && ! $previous?->is([T_NEW, T_FUNCTION, T_OBJECT_OPERATOR])) {
                    return "it calls a function: `{$token->text}()`".$at;
                }
                if ($previous?->is(['(', ',', ':', '[', '=', T_DOUBLE_ARROW, T_RETURN, '-'])
                    && $next?->is([')', ',', ']', ';'])
                    && ! in_array(strtolower($token->text), ['true', 'false', 'null', 'inf', 'nan'], true)) {
                    return "it uses a constant: `{$token->text}`".$at;
                }
            }
        }

        return $classes === 1 ? null : 'it declares no scene class';
    }
}
