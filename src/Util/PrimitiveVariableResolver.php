<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\Util;

use NetInventors\Shopware6PsalmPlugins\Util\Exception\CannotResolveFuncCallException;
use NetInventors\Shopware6PsalmPlugins\Util\Exception\NonBuiltInMethodCallException;
use NetInventors\Shopware6PsalmPlugins\Util\Exception\TooDeeplyNestedExpressionException;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Expression;

class PrimitiveVariableResolver
{
    private const MAX_DEPTH = 10;

    public static function resolve(Expr $expr, array $stmts, int $depth = 0): mixed
    {
        if (self::MAX_DEPTH < $depth) {
            $msg = <<<TEXT
Cannot resolve expression: nesting level exceeded the maximum allowed depth of %d. This is likely due to complex or recursive assignments.
TEXT;

            throw new TooDeeplyNestedExpressionException(\sprintf($msg, self::MAX_DEPTH));
        }

        if ($expr instanceof Expr\New_) {
            throw new NonBuiltInMethodCallException('Cannot resolve non-built-in method call.');
        }

        if ($expr instanceof Expr\MethodCall) {
            throw new NonBuiltInMethodCallException(\sprintf(
                'Cannot resolve non-built-in method call %s::%s().',
                $expr->var instanceof Expr\Variable ? $expr->var->name : 'anonymous',
                $expr->name->name
            ));
        }

        if ($expr instanceof Expr\StaticCall) {
            throw new NonBuiltInMethodCallException(\sprintf(
                'Cannot resolve non-built-in method call %s::%s().',
                $expr->class instanceof Name ? $expr->class->toString() : 'anonymous',
                $expr->name->name
            ));
        }

        if ($expr instanceof Expr\Cast) {
            $innerValue = self::resolve($expr->expr, $stmts, $depth + 1);

            if ($innerValue === null) {
                return null;
            }

            return match (true) {
                $expr instanceof Expr\Cast\String_ => (string) $innerValue,
                $expr instanceof Expr\Cast\Int_    => (int) $innerValue,
                $expr instanceof Expr\Cast\Bool_   => (bool) $innerValue,
                $expr instanceof Expr\Cast\Double  => (float) $innerValue,
                $expr instanceof Expr\Cast\Array_  => (array) $innerValue,
                $expr instanceof Expr\Cast\Object_ => (object) $innerValue,
                $expr instanceof Expr\Cast\Unset_  => null,
                default                            => null,
            };
        }

        if ($expr instanceof Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Scalar\LNumber) {
            return $expr->value;
        }

        if ($expr instanceof Expr\Array_) {
            $result = [];

            foreach ($expr->items as $item) {
                if ($item === null) {
                    continue;
                }

                $key = $item->key !== null
                    ? self::resolve($item->key, $stmts, $depth + 1)
                    : null;

                $value = self::resolve($item->value, $stmts, $depth + 1);

                if ($value === null) {
                    return null;
                }

                if ($key !== null) {
                    $result[$key] = $value;
                } else {
                    $result[] = $value;
                }
            }

            return $result;
        }

        if ($expr instanceof Expr\ConstFetch && $expr->name instanceof Name) {
            $const = \strtolower($expr->name->toString());

            if ($const === 'true') {
                return true;
            }
            if ($const === 'false') {
                return false;
            }
            if ($const === 'null') {
                return null;
            }
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left  = self::resolve($expr->left, $stmts, $depth + 1);
            $right = self::resolve($expr->right, $stmts, $depth + 1);

            return (null !== $left && null !== $right) ? $left . $right : null;
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name) {
            $func = \strtolower($expr->name->toString());

            if (\in_array($func, [ 'lcfirst', 'strtolower', 'strtoupper', 'ucfirst' ], true)) {
                if (0 === \count($expr->args)) {
                    return null;
                }

                $string  = self::resolve($expr->args[0]->value, $stmts, $depth + 1);

                if (\is_string($string)) {
                    return $func($string);
                }
            }

            if (\in_array($func, [ 'preg_replace', 'str_replace' ]) && 3 <= \count($expr->args)) {
                $search  = self::resolve($expr->args[0]->value, $stmts, $depth + 1);
                $replace = self::resolve($expr->args[1]->value, $stmts, $depth + 1);
                $subject = self::resolve($expr->args[2]->value, $stmts, $depth + 1);

                if (
                    (\is_string($search) || \is_array($search))
                    && (\is_string($replace) || \is_array($replace))
                    && (\is_string($subject) || \is_array($subject))
                ) {
                    return $func($search, $replace, $subject);
                }
            }

            if ('sprintf' === $func && 2 <= \count($expr->args)) {
                $format = self::resolve($expr->args[0]->value, $stmts, $depth + 1);

                if (!\is_string($format)) {
                    return null;
                }

                $args = [];

                foreach (\array_slice($expr->args, 1) as $arg) {
                    $val = self::resolve($arg->value, $stmts, $depth + 1);

                    if ($val === null) {
                        return null;
                    }

                    $args[] = $val;
                }

                try {
                    return \vsprintf($format, $args);
                } catch (\Throwable) {
                    return null;
                }
            }

            if (\in_array($func, [ 'implode', 'join' ], true)) {
                $args = $expr->args;

                if (1 === \count($args)) {
                    $array = self::resolve($args[0]->value, $stmts, $depth + 1);

                    return \is_array($array) ? \implode('', $array) : null;
                }

                if (2 <= \count($args)) {
                    $glue  = self::resolve($args[0]->value, $stmts, $depth + 1);
                    $array = self::resolve($args[1]->value, $stmts, $depth + 1);

                    return (\is_string($glue) && \is_array($array)) ? \implode($glue, $array) : null;
                }
            }

            throw new CannotResolveFuncCallException(<<<TEXT
Resolving the variable through function call "{$expr->name->toString()}" is not implemented yet.
If you need an implementation please submit an issue or make a contribution at https://gitlab.netinventors.de/shopware6/labs/psalm-plugins.
TEXT);
        }

        if ($expr instanceof Expr\Variable && \is_string($expr->name)) {
            foreach ($stmts as $stmt) {
                if (
                    $stmt instanceof Expression
                    && $stmt->expr instanceof Expr\Assign
                    && $stmt->expr->var instanceof Expr\Variable
                    && $stmt->expr->var->name === $expr->name
                ) {
                    return self::resolve($stmt->expr->expr, $stmts, $depth + 1);
                }
            }
        }

        return null;
    }
}
